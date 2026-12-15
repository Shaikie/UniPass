<?php

use App\Domain\Organizations\PilotRoles;
use App\Models\Event;
use App\Models\Organization;
use App\Models\PaymentIntent;
use App\Models\TicketCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('holds stock until a signed ticket callback and never issues twice or fulfills late payments', function () {
    $secret = str_repeat('ticket-fixture-', 4);
    config(['unipass.payment_mode' => 'sandbox', 'unipass.sandbox_async_tickets' => true, 'unipass.sandbox_webhook_secret' => $secret]);
    $org = Organization::create(['name' => 'Ticket test', 'slug' => 'ticket-test', 'type' => 'college']);
    $event = Event::create(['organization_id' => $org->id, 'title' => 'Ticket event', 'slug' => 'ticket-event',
        'starts_at' => now()->addDay(), 'ends_at' => now()->addDays(2), 'status' => 'published']);
    $category = TicketCategory::create(['event_id' => $event->id, 'name' => 'Regular', 'inventory' => 2, 'price_minor' => 1000, 'per_order_limit' => 1]);
    $user = User::create(['name' => 'Synthetic buyer', 'email' => 'buyer@example.test', 'password' => 'synthetic-only-password']);
    DB::table('memberships')->insert(['organization_id' => $org->id, 'user_id' => $user->id, 'status' => 'active']);
    $start = fn (string $key, array $input = []) => $this->actingAs($user)->postJson("/api/ticket-categories/$category->id/purchase",
        ['quantity' => 1] + $input, ['Idempotency-Key' => $key]);
    $holdKey = $this->actingAs($user)->postJson("/api/ticket-categories/$category->id/reserve", ['quantity' => 1])->assertCreated()->json('hold_key');
    $firstOrder = $start('first-ticket', ['hold_key' => $holdKey])->assertAccepted()->assertJsonPath('status', 'pending')->assertJsonCount(0, 'tickets')->json();
    $start('first-ticket', ['hold_key' => $holdKey])->assertAccepted()->assertJsonPath('id', $firstOrder['id']);
    $start('reused-hold', ['hold_key' => $holdKey])->assertConflict();
    $secondOrder = $start('second-ticket')->assertAccepted()->json();
    $start('oversell')->assertConflict();
    $first = PaymentIntent::where('order_id', $firstOrder['id'])->firstOrFail();
    $second = PaymentIntent::where('order_id', $secondOrder['id'])->firstOrFail();

    $send = function (PaymentIntent $payment, string $id, string $type = 'payment.confirmed', bool $invalid = false, int $delta = 0) use ($secret) {
        $body = json_encode(['id' => $id, 'type' => $type, 'reference' => $payment->provider_reference,
            'amount_minor' => $payment->amount_minor + $delta, 'currency' => $payment->currency], JSON_THROW_ON_ERROR);
        $time = now()->getTimestamp();

        return $this->call('POST', '/api/sandbox/webhooks/tickets', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_UNIPASS_TIMESTAMP' => (string) $time,
            'HTTP_X_UNIPASS_SIGNATURE' => $invalid ? str_repeat('0', 64) : hash_hmac('sha256', $time.'.'.$body, $secret),
        ], $body);
    };
    $send($first, 'bad-signature', invalid: true)->assertUnauthorized();
    $send($first, 'wrong-amount', delta: 1)->assertConflict();
    $this->assertDatabaseCount('tickets', 0);
    $this->assertDatabaseCount('ledger_transactions', 0);
    $send($first, 'received-first')->assertOk()->assertJsonPath('result', 'confirmed');
    $send($first, 'received-first')->assertOk()->assertJsonPath('result', 'duplicate');
    $send($second, 'received-first')->assertConflict();
    $send($first, 'old-first-failure', 'payment.failed')->assertOk()->assertJsonPath('result', 'recorded_without_change');
    $send($second, 'second-failure', 'payment.failed')->assertOk()->assertJsonPath('result', 'failed');
    $third = $start('third-ticket')->assertAccepted()->json();
    $thirdPayment = PaymentIntent::where('order_id', $third['id'])->firstOrFail();
    $this->travel(11)->minutes();
    $this->artisan('unipass:sandbox-expire-tickets')->assertSuccessful();
    $this->assertDatabaseHas('orders', ['id' => $third['id'], 'status' => 'expired']);
    $fourth = $start('fourth-ticket')->assertAccepted()->json();
    $send($thirdPayment, 'late-third')->assertOk()->assertJsonPath('result', 'review_required');
    $this->assertDatabaseHas('orders', ['id' => $third['id'], 'status' => 'review_required']);
    $this->assertDatabaseHas('orders', ['id' => $fourth['id'], 'status' => 'pending']);
    expect($category->fresh()->sold)->toBe(1);
    $this->assertDatabaseCount('tickets', 1);
    $this->assertDatabaseCount('ledger_transactions', 2);

    $staff = function (string $name, int $organization) {
        $staff = User::create(['name' => $name, 'email' => $name.'@example.test', 'password' => 'synthetic-only-password', 'email_verified_at' => now()]);
        DB::table('memberships')->insert(['organization_id' => $organization, 'user_id' => $staff->id, 'status' => 'active']);
        PilotRoles::grant($organization, $staff->id, 'finance-approver');

        return $staff;
    };
    $other = Organization::create(['name' => 'Other tenant', 'slug' => 'other-ticket-test', 'type' => 'college']);
    $foreign = $staff('foreign-finance', $other->id);
    $operator = $staff('finance-requester', $org->id);
    $approver = $staff('finance-approver', $org->id);
    $path = "/api/payments/$thirdPayment->id/late-refund";
    $reason = ['reason' => 'Verified callback arrived after ticket stock expired.'];
    $this->actingAs($user)->postJson($path, $reason)->assertForbidden();
    $this->actingAs($foreign)->postJson($path, $reason)->assertForbidden();
    $this->actingAs($operator)->postJson("/api/payments/$first->id/late-refund", $reason)->assertConflict();
    $refundId = $this->postJson($path, $reason)->assertCreated()->assertJsonPath('status', 'requested')->json('id');
    $this->postJson($path, $reason)->assertCreated()->assertJsonPath('id', $refundId);
    $decision = "/api/refunds/$refundId/decision";
    $approve = ['decision' => 'approved'];
    $this->postJson($decision, $approve)->assertForbidden();
    $this->actingAs($foreign)->postJson($decision, $approve)->assertForbidden();
    $this->actingAs($approver)->postJson($decision, $approve)->assertOk()->assertJsonPath('status', 'completed');
    $this->postJson($decision, $approve)->assertOk();
    $send($thirdPayment, 'late-third-again')->assertOk()->assertJsonPath('result', 'recorded_without_change');
    $this->assertDatabaseHas('orders', ['id' => $third['id'], 'status' => 'compensated']);
    $this->assertDatabaseHas('audit_logs', ['action' => 'refund.late_compensated', 'entity_id' => (string) $refundId]);
    $this->assertDatabaseHas('orders', ['id' => $fourth['id'], 'status' => 'pending']);
    $this->assertDatabaseCount('tickets', 1);
    $this->assertDatabaseCount('ledger_transactions', 2);
});

it('keeps assigned seating exclusive while pending and releases it after expiration', function () {
    $secret = str_repeat('seating-fixture-', 4);
    config(['unipass.payment_mode' => 'sandbox', 'unipass.sandbox_async_tickets' => true, 'unipass.sandbox_webhook_secret' => $secret]);
    $org = Organization::create(['name' => 'Seat test', 'slug' => 'seat-test', 'type' => 'college']);
    $event = Event::create(['organization_id' => $org->id, 'title' => 'Assigned event', 'slug' => 'assigned-event',
        'starts_at' => now()->addDay(), 'ends_at' => now()->addDays(2), 'status' => 'published']);
    $category = TicketCategory::create(['event_id' => $event->id, 'name' => 'Assigned', 'inventory' => 1, 'price_minor' => 1500, 'per_order_limit' => 1]);
    $user = User::create(['name' => 'Synthetic seat buyer', 'email' => 'seat@example.test', 'password' => 'synthetic-only-password']);
    DB::table('memberships')->insert(['organization_id' => $org->id, 'user_id' => $user->id, 'status' => 'active']);
    $layout = DB::table('venue_layouts')->insertGetId(['organization_id' => $org->id, 'name' => 'Test layout', 'venue' => 'Campus', 'layout' => '{}']);
    $seatId = DB::table('seats')->insertGetId(['venue_layout_id' => $layout, 'label' => 'A1']);
    DB::table('event_seats')->insert(['event_id' => $event->id, 'seat_id' => $seatId, 'status' => 'available']);
    $hold = fn () => $this->actingAs($user)->postJson("/api/events/$event->id/seat-holds", ['seat_id' => $seatId]);
    $checkout = fn (string $key, string $holdKey) => $this->postJson("/api/ticket-categories/$category->id/purchase",
        ['quantity' => 1, 'seat_hold_key' => $holdKey], ['Idempotency-Key' => $key]);
    $originalKey = $hold()->assertCreated()->json('hold_key');
    $checkout('seats-first', $originalKey)->assertAccepted();
    $checkout('seats-first', $originalKey)->assertAccepted();
    $checkout('seats-second', $originalKey)->assertConflict();
    $hold()->assertConflict();
    $this->travel(11)->minutes();
    $this->artisan('unipass:sandbox-expire-tickets')->assertSuccessful();
    $freshKey = $hold()->assertCreated()->json('hold_key');
    $replacement = $checkout('seats-replacement', $freshKey)->assertAccepted()->json();
    $payment = PaymentIntent::where('order_id', $replacement['id'])->firstOrFail();
    $body = json_encode(['id' => 'confirm-assigned', 'type' => 'payment.confirmed', 'reference' => $payment->provider_reference,
        'amount_minor' => $payment->amount_minor, 'currency' => $payment->currency], JSON_THROW_ON_ERROR);
    $time = now()->getTimestamp();
    $this->call('POST', '/api/sandbox/webhooks/tickets', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_UNIPASS_TIMESTAMP' => (string) $time,
        'HTTP_X_UNIPASS_SIGNATURE' => hash_hmac('sha256', $time.'.'.$body, $secret),
    ], $body)->assertOk()->assertJsonPath('result', 'confirmed');
    $this->assertDatabaseCount('tickets', 1);
    $this->assertDatabaseHas('event_seats', ['event_id' => $event->id, 'seat_id' => $seatId, 'status' => 'booked', 'ticket_id' => DB::table('tickets')->value('id')]);
});
