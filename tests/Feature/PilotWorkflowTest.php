<?php

use App\Domain\Ledger\LedgerLabels;
use App\Domain\Organizations\PilotRoles;
use App\Domain\Payments\ReconcileStatement;
use App\Domain\Payments\RefundProration;
use App\Domain\Payments\VerifyPaymentRecords;
use App\Models\Campaign;
use App\Models\Event;
use App\Models\PaymentIntent;
use App\Models\Ticket;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;

uses(RefreshDatabase::class);

function pilotSetup(): array
{
    config(['unipass.demo_seed' => true, 'unipass.payment_mode' => 'sandbox']);
    test()->seed(DatabaseSeeder::class);

    return [
        User::where('email', 'demo@unipass.test')->firstOrFail(),
        User::where('email', 'organizer@unipass.test')->firstOrFail(),
        User::where('email', 'scanner@unipass.test')->firstOrFail(),
        (int) DB::table('organizations')->where('slug', 'coict')->value('id'),
        Event::where('slug', 'coict-innovation-week')->firstOrFail(),
    ];
}

it('opens the student portal for an account awaiting membership and lets a reviewer enroll them', function () {
    [, $reviewer, , $org] = pilotSetup();
    PilotRoles::grant($org, $reviewer->id, 'student-reviewer');
    $student = User::create(['name' => 'Student', 'email' => 'student@example.test', 'password' => 'test-password-123']);
    $this->withoutVite()->actingAs($student)->get('/dashboard')->assertInertia(fn (AssertableInertia $page) => $page->component('Dashboard')->has('memberships', 0));
    $data = ['organization_id' => $org, 'student_number' => 'TEST-001'];
    $request = $this->postJson('/api/student-verifications', $data)->assertCreated()->assertJsonPath('student_number', 'TEST-001')->json('id');
    expect(DB::table('student_verifications')->where('id', $request)->value('student_number'))->not->toBe('TEST-001');
    $this->postJson('/api/student-verifications', $data)->assertConflict();
    $this->withoutVite()->actingAs($reviewer)->get("/workspaces/$org")->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('verifications.0.student_number', 'TEST-001'));
    $this->actingAs($reviewer)->postJson("/api/student-verifications/$request/review", ['status' => 'approved'])->assertOk();
    $this->assertDatabaseHas('memberships', ['organization_id' => $org, 'user_id' => $student->id, 'status' => 'active']);
});

it('completes a reserved sandbox ticket, exposes a wallet ticket and records check-in', function () {
    [$student, , $scanner, , $event] = pilotSetup();
    $category = $event->ticketCategories()->firstOrFail();
    $this->actingAs($student);
    $hold = $this->postJson("/api/ticket-categories/{$category->id}/reserve", ['quantity' => 1])->assertCreated()->json('hold_key');
    $checkout = ['quantity' => 1, 'hold_key' => $hold];
    $headers = ['Idempotency-Key' => 'pilot-checkout-01'];
    $order = $this->postJson("/api/ticket-categories/{$category->id}/purchase", $checkout, $headers)->assertCreated()->json();
    $this->postJson("/api/ticket-categories/{$category->id}/purchase", $checkout, $headers)->assertCreated()->assertJsonPath('id', $order['id']);
    $this->assertDatabaseHas('reservations', ['hold_key' => $hold, 'status' => 'consumed']);
    $ticket = $order['tickets'][0]['public_id'];
    $this->withoutVite()->get('/wallet')->assertInertia(fn (AssertableInertia $page) => $page->component('Wallet')->has('tickets.data', 1));
    $code = $this->getJson("/wallet/$ticket/code")->assertOk()->json('code');
    $this->actingAs($scanner)->postJson("/api/events/{$event->id}/scan", ['public_id' => $ticket, 'token' => $code])->assertOk()->assertJsonPath('result', 'valid');
    $this->assertDatabaseHas('tickets', ['public_id' => $ticket, 'status' => 'used']);
});

it('restricts event management to organizers and supports full sandbox refunds', function () {
    [$student, $organizer, , $org, $event] = pilotSetup();
    $details = ['organization_id' => $org, 'title' => 'Pilot conference', 'slug' => 'pilot-conference', 'starts_at' => now()->addDay(), 'ends_at' => now()->addDays(2)];
    $this->actingAs($organizer)->postJson('/api/events', $details)->assertCreated();
    $category = $event->ticketCategories()->firstOrFail();
    $order = $this->actingAs($student)->postJson("/api/ticket-categories/{$category->id}/purchase", ['quantity' => 1], ['Idempotency-Key' => 'pilot-refund-01'])->assertCreated()->json();
    $payment = DB::table('payment_intents')->where('order_id', $order['id'])->value('id');
    $refund = $this->postJson("/api/payments/$payment/refund", ['amount_minor' => $order['total_minor']])->assertCreated()->assertJsonPath('status', 'requested')->json('id');
    $approver = User::where('email', 'approver@unipass.test')->firstOrFail();
    $this->actingAs($approver)->postJson("/api/refunds/$refund/decision", ['decision' => 'approved'])->assertOk()->assertJsonPath('status', 'completed');
    expect($category->fresh()->sold)->toBe(0);
    expect(Ticket::where('order_id', $order['id'])->firstOrFail()->status)->toBe('cancelled');
});

it('records a sandbox contribution and displays the campaign total', function () {
    [$student] = pilotSetup();
    $campaign = DB::table('campaigns')->where('title', 'Student Welfare Fund')->first();
    $this->actingAs($student)->postJson("/api/campaigns/{$campaign->id}/contribute", ['amount_minor' => 1000, 'anonymous' => true], ['Idempotency-Key' => 'pilot-donate-01'])->assertCreated()->assertJsonPath('status', 'confirmed');
    $this->getJson('/api/campaigns')->assertOk()->assertJsonPath('data.0.title', 'Student Welfare Fund');
    expect((int) DB::table('contributions')->where('campaign_id', $campaign->id)->sum('amount_minor'))->toBe(1000);
});

it('sends a local reset notification and accepts a valid reset link', function () {
    $student = User::create(['name' => 'Reset test', 'email' => 'reset@example.test', 'password' => 'initial-password-123']);
    Notification::fake();
    $this->from('/forgot-password')->post('/forgot-password', ['email' => $student->email])->assertRedirect('/forgot-password');
    $token = null;
    Notification::assertSentTo($student, ResetPassword::class, function ($notification) use (&$token) {
        $token = $notification->token;

        return true;
    });
    $this->post('/reset-password', ['email' => $student->email, 'token' => $token, 'password' => 'changed-password-123', 'password_confirmation' => 'changed-password-123'])->assertRedirect('/login');
    expect(Hash::check('changed-password-123', $student->fresh()->password))->toBeTrue();
});

it('assigns a held seat to its issued ticket and releases it on refund', function () {
    [$student, $organizer, , $org] = pilotSetup();
    $event = $this->actingAs($organizer)->postJson('/api/events', [
        'organization_id' => $org, 'title' => 'Seated pilot', 'slug' => 'seated-pilot',
        'starts_at' => now()->addDay(), 'ends_at' => now()->addDays(2),
    ])->assertCreated()->json('id');
    $category = $this->postJson("/api/events/$event/ticket-categories", ['name' => 'Standard', 'price_minor' => 5000, 'inventory' => 2, 'per_order_limit' => 1])->assertCreated()->json('id');
    $this->postJson("/api/events/$event/seating", ['count' => 2])->assertCreated();
    $this->postJson("/api/events/$event/publish")->assertOk();
    $seat = $this->actingAs($student)->getJson("/api/events/$event/seats")->assertOk()->assertJsonCount(2, 'seats')->json('seats.0.id');
    $reservation = $this->postJson("/api/events/$event/seat-holds", ['seat_id' => $seat])->assertCreated()->json('hold_key');
    $order = $this->postJson("/api/ticket-categories/$category/purchase", ['quantity' => 1, 'seat_hold_key' => $reservation], ['Idempotency-Key' => 'reserved-seat-01'])->assertCreated()->json();
    $this->assertDatabaseHas('event_seats', ['event_id' => $event, 'seat_id' => $seat, 'status' => 'booked', 'ticket_id' => $order['tickets'][0]['id']]);
    $payment = DB::table('payment_intents')->where('order_id', $order['id'])->value('id');
    $refund = $this->postJson("/api/payments/$payment/refund", ['amount_minor' => $order['total_minor']])->assertCreated()->assertJsonPath('status', 'requested')->json('id');
    $approver = User::where('email', 'approver@unipass.test')->firstOrFail();
    $this->actingAs($approver)->postJson("/api/refunds/$refund/decision", ['decision' => 'approved'])->assertOk()->assertJsonPath('status', 'completed');
    $this->actingAs($student)->getJson("/api/events/$event/seats")->assertOk()->assertJsonCount(2, 'seats');
});

it('requires a separate tenant approver and never posts the sandbox refund twice', function () {
    [$student, $organizer, , $org, $event] = pilotSetup();
    $category = $event->ticketCategories()->firstOrFail();
    $approver = User::where('email', 'approver@unipass.test')->firstOrFail();
    PilotRoles::grant($org, $student->id, 'finance-approver');
    $order = $this->actingAs($student)->postJson("/api/ticket-categories/{$category->id}/purchase", ['quantity' => 1], [
        'Idempotency-Key' => 'refund-separation-01',
    ])->assertCreated()->json();
    $payment = DB::table('payment_intents')->where('order_id', $order['id'])->value('id');
    $this->actingAs($organizer)->postJson("/api/payments/$payment/refund")->assertForbidden();
    $refund = $this->actingAs($student)->postJson("/api/payments/$payment/refund")->assertCreated()->assertJsonPath('status', 'requested')->json('id');
    $this->postJson("/api/payments/$payment/refund")->assertCreated()->assertJsonPath('id', $refund);
    $this->postJson("/api/refunds/$refund/decision", ['decision' => 'approved'])->assertForbidden();
    $this->actingAs($organizer)->postJson("/api/refunds/$refund/decision", ['decision' => 'approved'])->assertForbidden();
    expect($category->fresh()->sold)->toBe(1);
    $this->actingAs($approver)->postJson("/api/refunds/$refund/decision", ['decision' => 'approved'])->assertOk()->assertJsonPath('status', 'completed');
    $this->postJson("/api/refunds/$refund/decision", ['decision' => 'approved'])->assertOk();
    $this->postJson("/api/refunds/$refund/decision", ['decision' => 'rejected'])->assertConflict();
    expect($category->fresh()->sold)->toBe(0);
    expect(DB::table('ledger_transactions')->where('organization_id', $org)->where('description', 'like', 'Refund%')->count())->toBe(2);
});

it('issues one verifiable certificate per attendee only after authorized completion', function () {
    [$student, $organizer, $scanner, , $event] = pilotSetup();
    $category = $event->ticketCategories()->firstOrFail();
    $data = $this->actingAs($student)->postJson("/api/ticket-categories/{$category->id}/purchase", ['quantity' => 1], ['Idempotency-Key' => 'certificate-flow'])->assertCreated()->json();
    $ticket = $data['tickets'][0]['public_id'];
    $code = $this->getJson("/wallet/$ticket/code")->assertOk()->json('code');
    $this->post("/wallet/attendance/$event->id")->assertNotFound();
    $this->postJson("/api/events/$event->id/complete", ['certificates' => true])->assertForbidden();
    $this->actingAs($organizer)->postJson("/api/events/$event->id/complete", ['certificates' => true])->assertConflict();
    $this->actingAs($scanner)->postJson("/api/events/$event->id/scan", ['public_id' => $ticket, 'token' => $code])->assertOk()->assertJsonPath('result', 'valid');

    $this->travel(17)->days();
    $this->actingAs($organizer)->postJson("/api/events/$event->id/complete", ['certificates' => true])->assertOk()->assertJsonPath('status', 'completed');
    $this->post("/wallet/attendance/$event->id")->assertForbidden();
    $this->actingAs($scanner)->postJson("/api/events/$event->id/scan", ['public_id' => $ticket, 'token' => $code])->assertOk()->assertJsonPath('result', 'closed');
    $issued = $this->actingAs($student)->post("/wallet/attendance/$event->id")->assertRedirect();
    $link = $issued->headers->get('Location');
    $this->post("/wallet/attendance/$event->id")->assertRedirect($link);
    $this->get($link)->assertOk()->assertSee('Certificate of attendance')->assertSee($student->name);
    $certificate = basename($link);
    $this->getJson("/verify/certificate/$certificate")->assertOk()->assertJsonPath('valid', true)->assertDontSee($student->name);
    $this->actingAs($scanner)->get($link)->assertNotFound();
    $this->deleteJson("/api/events/$event->id/certificates/$certificate")->assertForbidden();
    $this->actingAs($organizer)->deleteJson("/api/events/$event->id/certificates/$certificate")->assertNoContent();
    $this->getJson("/verify/certificate/$certificate")->assertNotFound();
    $this->assertDatabaseCount('attendance_certificates', 1);
});

it('sets a draft category sales window in EAT and enforces its exact cutoff', function () {
    [$student, $organizer, , $org] = pilotSetup();
    $this->travelTo(now()->addMinute()->startOfMinute());
    try {
        $now = now();
        $start = $now->copy()->addHour();
        $end = $start->copy()->addHour();
        $event = $this->actingAs($organizer)->postJson('/api/events', [
            'organization_id' => $org, 'title' => 'Timed category', 'slug' => 'timed-category',
            'starts_at' => $now->copy()->addDay(), 'ends_at' => $now->copy()->addDays(2),
        ])->assertCreated()->json('id');
        $category = $this->postJson("/api/events/$event/ticket-categories", [
            'name' => 'Early admission', 'price_minor' => 1000, 'inventory' => 10, 'per_order_limit' => 1,
        ])->assertCreated()->json('id');
        $window = "/api/events/$event/ticket-categories/$category/sales-window";
        $valid = ['sales_start' => $start->copy()->setTimezone('Africa/Dar_es_Salaam')->toIso8601String(),
            'sales_end' => $end->copy()->setTimezone('Africa/Dar_es_Salaam')->toIso8601String()];
        $this->patchJson($window, [...$valid, 'sales_end' => $valid['sales_start']])->assertUnprocessable();
        $this->actingAs($student)->patchJson($window, $valid)->assertForbidden();
        $this->actingAs($organizer)->patchJson($window, $valid)->assertOk();
        $this->assertDatabaseHas('ticket_categories', ['id' => $category, 'sales_start' => $start->toDateTimeString(), 'sales_end' => $end->toDateTimeString()]);
        $this->postJson("/api/events/$event/publish")->assertOk();
        $this->patchJson($window, [])->assertConflict();
        $this->actingAs($student)->postJson("/api/ticket-categories/$category/reserve", ['quantity' => 1])->assertConflict();
        $this->travelTo($start);
        $this->postJson("/api/ticket-categories/$category/reserve", ['quantity' => 1])->assertCreated();
        $this->travelTo($end);
        $this->postJson("/api/ticket-categories/$category/reserve", ['quantity' => 1])->assertConflict();
        $this->postJson("/api/ticket-categories/$category/purchase", ['quantity' => 1], ['Idempotency-Key' => 'timed-close-001'])->assertConflict();
    } finally {
        $this->travelBack();
    }
});

it('refunds one-time contributions in independently approved portions with exact cumulative accounting', function () {
    [$student, $organizer, , $org] = pilotSetup();
    $approver = User::where('email', 'approver@unipass.test')->firstOrFail();
    PilotRoles::grant($org, $student->id, 'finance-approver');
    $campaign = Campaign::create([
        'organization_id' => $org, 'title' => 'Partial contribution fixture', 'status' => 'published', 'currency' => 'TZS',
    ]);
    $contribution = $this->actingAs($student)->postJson("/api/campaigns/$campaign->id/contribute", ['amount_minor' => 5000], [
        'Idempotency-Key' => 'contribution-partial-sandbox-01',
    ])->assertCreated()->json('id');
    $payment = DB::table('payment_intents')->where('contribution_id', $contribution)->first();
    $request = "/api/payments/$payment->id/refund";
    $firstKey = ['Idempotency-Key' => 'partial-refund-first'];
    $secondKey = ['Idempotency-Key' => 'partial-refund-second'];
    $this->postJson($request, ['amount_minor' => 1])->assertUnprocessable();
    $this->actingAs($organizer)->postJson($request, ['amount_minor' => 2001], $firstKey)->assertForbidden();
    $first = $this->actingAs($student)->postJson($request, ['amount_minor' => 2001], $firstKey)->assertCreated()->json('id');
    $this->postJson($request, ['amount_minor' => 2001], $firstKey)->assertCreated()->assertJsonPath('id', $first);
    $this->postJson($request, ['amount_minor' => 2002], $firstKey)->assertConflict();
    $this->postJson($request, ['amount_minor' => 1000], $secondKey)->assertConflict();
    $this->postJson($request, ['amount_minor' => 2001], $secondKey)->assertConflict();
    $approve = fn ($refund) => $this->postJson("/api/refunds/$refund/decision", ['decision' => 'approved']);
    $approve($first)->assertForbidden();
    $this->actingAs($approver);
    $approve($first)->assertOk()->assertJsonPath('status', 'completed');
    $approve($first)->assertOk();
    $this->assertDatabaseHas('payment_intents', ['id' => $payment->id, 'status' => 'confirmed']);
    $principal = RefundProration::portion(5000, (int) $payment->amount_minor, 2001);
    $this->assertDatabaseHas('contributions', ['id' => $contribution, 'refunded_principal_minor' => $principal, 'status' => 'confirmed']);
    $items = collect($this->getJson('/api/campaigns')->assertOk()->json('data'));
    expect((int) $items->firstWhere('id', $campaign->id)['raised_minor'])->toBe(5000 - $principal);
    expect(app(VerifyPaymentRecords::class)->issues($org))->toBe([]);
    $this->actingAs($student)->postJson($request, ['amount_minor' => (int) $payment->amount_minor], $secondKey)->assertUnprocessable();
    $last = $this->postJson($request, ['amount_minor' => (int) $payment->amount_minor - 2001], $secondKey)->assertCreated()->json('id');
    $this->actingAs($approver);
    $approve($last)->assertOk()->assertJsonPath('status', 'completed');
    $this->assertDatabaseHas('payment_intents', ['id' => $payment->id, 'status' => 'refunded']);
    $this->assertDatabaseHas('contributions', ['id' => $contribution, 'refunded_principal_minor' => 5000, 'status' => 'refunded']);
    expect(DB::table('refunds')->where('payment_intent_id', $payment->id)->distinct()->count('provider_reference'))->toBe(2);
    $statement = fopen('php://temp', 'w+');
    fputcsv($statement, ReconcileStatement::HEADER, escape: '');
    fputcsv($statement, ['charge', $payment->provider_reference, $payment->amount_minor, 'TZS', 0], escape: '');
    foreach (DB::table('refunds')->where('payment_intent_id', $payment->id)->orderBy('id')->get() as $row) {
        fputcsv($statement, ['refund', $row->provider_reference, $row->amount_minor, 'TZS', 0], escape: '');
    }
    rewind($statement);
    $day = now('Africa/Dar_es_Salaam')->toDateString();
    $reconciled = app(ReconcileStatement::class)->compare($org, 'sandbox', $day, $day, $statement);
    fclose($statement);
    expect($reconciled['matched'])->toBe(3)->and($reconciled['issues'])->toBe([]);

    $reversals = DB::table('ledger_entries as e')->join('ledger_transactions as t', 't.id', '=', 'e.ledger_transaction_id')
        ->join('ledger_accounts as a', 'a.id', '=', 'e.ledger_account_id')->where('t.organization_id', $org)
        ->whereIn('t.description', ["Refund $first", "Refund fee $first", "Refund $last", "Refund fee $last"])->where('e.direction', 'debit');
    expect((int) (clone $reversals)->where('a.code', 'ORGANIZER_FUNDS')->sum('e.amount_minor'))->toBe((int) $payment->net_minor)
        ->and((int) (clone $reversals)->where('a.code', 'PLATFORM_REVENUE')->sum('e.amount_minor'))->toBe((int) $payment->fee_minor)
        ->and(app(VerifyPaymentRecords::class)->issues($org))->toBe([]);
});

it('refunds selected tickets without cancelling the rest and accounts for the entire payment', function () {
    [$student, , , $org, $event] = pilotSetup();
    $approver = User::where('email', 'approver@unipass.test')->firstOrFail();
    $category = $event->ticketCategories()->firstOrFail();
    $order = $this->actingAs($student)->postJson("/api/ticket-categories/$category->id/purchase", ['quantity' => 3], ['Idempotency-Key' => 'selected-order-1'])->assertCreated()->json();
    $payment = DB::table('payment_intents')->where('order_id', $order['id'])->first();
    $tickets = Ticket::query()->where('order_id', $order['id'])->orderBy('id')->get()->all();
    $url = "/api/payments/$payment->id/refund";
    $this->postJson($url, ['amount_minor' => 1], ['Idempotency-Key' => 'arbitrary-amount'])->assertUnprocessable();
    $first = ['ticket_codes' => [$tickets[0]->public_id]];
    $firstKey = ['Idempotency-Key' => 'selected-refund-01'];
    $this->postJson($url, $first)->assertUnprocessable();
    $requested = $this->postJson($url, $first, $firstKey)->assertCreated()->json();
    $this->postJson($url, $first, $firstKey)->assertCreated()->assertJsonPath('id', $requested['id']);
    $this->postJson($url, ['ticket_codes' => [$tickets[1]->public_id]], $firstKey)->assertConflict();
    $this->actingAs($approver)->postJson("/api/refunds/{$requested['id']}/decision", ['decision' => 'approved'])->assertOk();
    expect($tickets[0]->fresh()->status)->toBe('cancelled')
        ->and($tickets[1]->fresh()->status)->toBe('valid')
        ->and($category->fresh()->sold)->toBe(2);
    $this->assertDatabaseHas('payment_intents', ['id' => $payment->id, 'status' => 'confirmed']);
    $this->assertDatabaseHas('orders', ['id' => $order['id'], 'status' => 'paid']);
    expect(app(VerifyPaymentRecords::class)->issues($org))->toBe([]);
    $this->actingAs($student)->withoutVite()->get('/wallet')->assertInertia(fn (AssertableInertia $p) => $p->has('payments.0.ticket_options', 2));
    $this->postJson($url, $first, ['Idempotency-Key' => 'selected-repeat-cancelled'])->assertConflict();
    $last = $this->postJson($url, ['ticket_codes' => [$tickets[2]->public_id, $tickets[1]->public_id]], ['Idempotency-Key' => 'selected-refund-02'])->assertCreated()->json();
    expect($requested['amount_minor'] + $last['amount_minor'])->toBe((int) $payment->amount_minor);
    $this->actingAs($approver)->postJson("/api/refunds/{$last['id']}/decision", ['decision' => 'approved'])->assertOk();
    $this->assertDatabaseHas('payment_intents', ['id' => $payment->id, 'status' => 'refunded']);
    $this->assertDatabaseHas('orders', ['id' => $order['id'], 'status' => 'refunded']);
    expect($category->fresh()->sold)->toBe(0)->and(app(VerifyPaymentRecords::class)->issues($org))->toBe([]);
});

it('holds a released assigned seat and category inventory together for the next eligible member', function () {
    [$student, $organizer, $scanner, $org] = pilotSetup();
    $event = $this->actingAs($organizer)->postJson('/api/events', [
        'organization_id' => $org, 'title' => 'Assigned queue', 'slug' => 'assigned-queue',
        'starts_at' => now()->addDay(), 'ends_at' => now()->addDays(2),
    ])->assertCreated()->json('id');
    $category = $this->postJson("/api/events/$event/ticket-categories", ['name' => 'Standard', 'price_minor' => 5000, 'inventory' => 1, 'per_order_limit' => 1])->assertCreated()->json('id');
    $this->postJson("/api/events/$event/seating", ['count' => 1])->assertCreated();
    $this->postJson("/api/events/$event/publish")->assertOk();
    $seat = $this->actingAs($student)->getJson("/api/events/$event/seats")->assertOk()->json('seats.0.id');
    $holdEndpoint = "/api/events/$event/seat-holds";
    $queue = "/api/ticket-categories/$category/waitlist";
    $purchase = "/api/ticket-categories/$category/purchase";
    $this->actingAs($scanner)->postJson($queue, ['operation' => 'join', 'quantity' => 1])->assertConflict();
    $old = $this->actingAs($student)->postJson($holdEndpoint, ['seat_id' => $seat])->assertCreated()->json('hold_key');
    $this->actingAs($scanner)->postJson($queue, ['operation' => 'join', 'quantity' => 1])->assertOk()->assertJsonPath('position', 1);
    $this->actingAs($organizer)->postJson($queue, ['operation' => 'join', 'quantity' => 1])->assertOk()->assertJsonPath('position', 2);
    $this->postJson($queue, ['operation' => 'claim'])->assertConflict();
    $original = $this->actingAs($student)->postJson($purchase, ['quantity' => 1, 'seat_hold_key' => $old], ['Idempotency-Key' => 'original-seat-holder'])->assertCreated()->json('id');
    $payment = DB::table('payment_intents')->where('order_id', $original)->value('id');
    $refund = $this->postJson("/api/payments/$payment/refund")->assertCreated()->json('id');
    $this->actingAs(User::where('email', 'approver@unipass.test')->firstOrFail())
        ->postJson("/api/refunds/$refund/decision", ['decision' => 'approved'])->assertOk();
    $this->actingAs($student)->postJson($holdEndpoint, ['seat_id' => $seat])->assertConflict();
    $this->actingAs($organizer)->postJson($queue, ['operation' => 'claim'])->assertConflict();
    $this->actingAs($scanner)->postJson($queue, ['operation' => 'claim'])->assertOk()->assertJsonPath('status', 'claimed');
    $reservation = DB::table('reservations')->where('user_id', $scanner->id)->where('status', 'held')->first();
    $seatHold = DB::table('seat_holds')->where('reservation_id', $reservation->id)->first();
    $this->withoutVite()->get('/wallet')->assertInertia(fn (AssertableInertia $p) => $p
        ->where('holds.0.hold_key', $reservation->hold_key)->where('holds.0.seat_hold_key', $seatHold->hold_key));
    $this->postJson($purchase, ['quantity' => 1, 'seat_hold_key' => $seatHold->hold_key], ['Idempotency-Key' => 'missing-reservation'])->assertConflict();
    $issued = $this->postJson($purchase, ['quantity' => 1, 'hold_key' => $reservation->hold_key, 'seat_hold_key' => $seatHold->hold_key], ['Idempotency-Key' => 'claimed-reservation'])
        ->assertCreated()->assertJsonCount(1, 'tickets')->json('tickets.0.id');
    $this->assertDatabaseHas('event_seats', ['event_id' => $event, 'seat_id' => $seat, 'ticket_id' => $issued, 'status' => 'booked']);
    $this->assertDatabaseHas('seat_holds', ['id' => $seatHold->id, 'status' => 'consumed']);
    $this->assertDatabaseHas('reservations', ['id' => $reservation->id, 'status' => 'consumed']);
});

it('audits campaign draft edits, uses an exclusive EAT deadline and freezes published terms', function () {
    [$student, $organizer, , $org] = pilotSetup();
    $this->travelTo(now()->startOfDay()->setDate(2027, 1, 2));
    $id = $this->actingAs($organizer)->postJson('/api/campaigns', [
        'organization_id' => $org, 'title' => 'Campaign draft', 'currency' => 'TZS',
    ])->assertCreated()->json('id');

    $this->actingAs($student)->patchJson("/api/campaigns/$id", ['title' => 'Unauthorized'])->assertForbidden();
    $this->actingAs($organizer)->patchJson("/api/campaigns/$id", ['organization_id' => $org + 1])->assertUnprocessable();
    $this->patchJson("/api/campaigns/$id", ['fixed_amount_minor' => 100000001])->assertUnprocessable();
    $this->patchJson("/api/campaigns/$id", [
        'title' => 'Books fund', 'fixed_amount_minor' => 1000, 'deadline' => '2027-01-03T00:00:00+03:00',
        'allow_anonymous' => true,
    ])->assertOk()->assertJsonPath('deadline', '2027-01-02T21:00:00.000000Z');
    $this->assertDatabaseHas('audit_logs', ['entity_id' => $id, 'organization_id' => $org, 'action' => 'campaign.updated', 'actor_id' => $organizer->id]);
    expect(collect($this->getJson('/api/campaigns')->assertOk()->json('data'))->pluck('id')->all())->not->toContain($id);
    PilotRoles::grant($org, $organizer->id, 'organization-admin');
    $administrator = User::where('email', 'administrator@unipass.test')->firstOrFail();
    $coOrganizer = User::where('email', 'reviewer@unipass.test')->firstOrFail();
    PilotRoles::grant($org, $coOrganizer->id, 'organizer');
    PilotRoles::grant($org, $coOrganizer->id, 'organization-admin');
    $this->actingAs($coOrganizer)->patchJson("/api/campaigns/$id", ['description' => 'Co-edited terms'])->assertOk();
    $this->actingAs($organizer)->postJson("/api/campaigns/$id/publish")->assertOk()->assertJsonPath('status', 'pending_approval');
    $this->postJson("/api/campaigns/$id/publish")->assertConflict();
    $this->patchJson("/api/campaigns/$id", ['title' => 'Do not edit'])->assertConflict();
    $this->postJson("/api/campaigns/$id/review", ['decision' => 'approved'])->assertForbidden();
    $this->actingAs($coOrganizer)->postJson("/api/campaigns/$id/review", ['decision' => 'approved'])->assertForbidden();
    $this->withoutVite()->get("/workspaces/$org")->assertInertia(fn (AssertableInertia $p) => $p->has('campaignReviews', 0));
    $this->actingAs($student)->postJson("/api/campaigns/$id/review", ['decision' => 'approved'])->assertForbidden();
    $this->postJson("/api/campaigns/$id/contribute", ['amount_minor' => 1000], ['Idempotency-Key' => 'not-approved-yet'])->assertConflict();
    expect(collect($this->getJson('/api/campaigns')->assertOk()->json('data'))->pluck('id')->all())->not->toContain($id);
    $this->actingAs($administrator)->postJson("/api/campaigns/$id/review", ['decision' => 'rejected'])->assertUnprocessable();
    $this->postJson("/api/campaigns/$id/review", ['decision' => 'rejected', 'reason' => 'Clarify intended use'])->assertOk()->assertJsonPath('status', 'draft');
    $this->actingAs($organizer)->withoutVite()->get("/workspaces/$org")->assertInertia(fn (AssertableInertia $p) => $p
        ->where('campaigns.0.last_review_reason', 'Clarify intended use'));
    $this->patchJson("/api/campaigns/$id", ['description' => 'Books for the library'])->assertOk();
    $this->postJson("/api/campaigns/$id/publish")->assertOk()->assertJsonPath('status', 'pending_approval');
    $this->actingAs($administrator)->postJson("/api/campaigns/$id/review", ['decision' => 'approved'])->assertOk()->assertJsonPath('status', 'published');
    $this->postJson("/api/campaigns/$id/review", ['decision' => 'approved'])->assertConflict();
    $this->assertDatabaseHas('campaign_reviews', ['campaign_id' => $id, 'organization_id' => $org, 'submitted_by' => $organizer->id, 'decided_by' => $administrator->id, 'status' => 'approved']);
    $this->assertDatabaseHas('audit_logs', ['entity_id' => $id, 'organization_id' => $org, 'actor_id' => $administrator->id, 'action' => 'campaign.review_approved']);
    expect(collect($this->getJson('/api/campaigns')->assertOk()->json('data'))->pluck('id')->all())->toContain($id);

    $this->travelTo(now()->setTime(21, 0));
    expect(collect($this->getJson('/api/campaigns')->assertOk()->json('data'))->pluck('id')->all())->not->toContain($id);
    $this->actingAs($student)->postJson("/api/campaigns/$id/contribute", [
        'amount_minor' => 1000,
    ], ['Idempotency-Key' => 'books-closed-at-cutoff'])->assertConflict();
    $this->actingAs($organizer)->postJson("/api/campaigns/$id/close")->assertOk()->assertJsonPath('status', 'closed');
});

it('lists only consenting participants and separates net fixed-campaign payment states', function () {
    [$student, $organizer, $scanner, $org] = pilotSetup();
    $admin = User::where('email', 'administrator@unipass.test')->firstOrFail();
    $campaign = Campaign::create(['organization_id' => $org, 'title' => 'Fixed campaign reporting', 'currency' => 'TZS',
        'fixed_amount_minor' => 1000, 'status' => 'published', 'allow_anonymous' => true]);
    $id = $campaign->id;
    $join = "/campaigns/$id/participation";
    $cont = "/api/campaigns/$id/contribute";
    $roster = "/workspaces/$org/campaigns/$id/participants";
    $this->withoutVite();

    $this->actingAs($student)->postJson($join, [])->assertUnprocessable();
    foreach ([$student, $scanner, $admin] as $actor) {
        $this->actingAs($actor)->postJson($join, ['consent' => true])->assertNoContent();
    }
    $this->postJson($join, ['consent' => true])->assertNoContent();
    $this->assertDatabaseCount('campaign_participants', 3);
    foreach ([[$student, false], [$scanner, false], [$admin, true], [$organizer, false]] as [$actor, $anonymous]) {
        $this->actingAs($actor)->postJson($cont, ['amount_minor' => 1000, 'anonymous' => $anonymous],
            ['Idempotency-Key' => 'fixed-roster-'.$actor->id])->assertCreated();
    }
    DB::table('contributions')->where('campaign_id', $id)->where('user_id', $scanner->id)->update(['refunded_principal_minor' => 400]);
    $this->actingAs($scanner)->get($join)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertInertia(fn (AssertableInertia $p) => $p->component('CampaignParticipation')->where('participant.net_minor', 600)->where('participant.status', 'partial'));
    $this->get($roster)->assertForbidden();
    $this->actingAs($organizer)->get("$roster?payment=invalid", ['Accept' => 'application/json'])->assertUnprocessable();
    foreach (['paid' => 1000, 'partial' => 600, 'outstanding' => 0] as $status => $amount) {
        $this->get("$roster?payment=$status")->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->component('CampaignRoster')
            ->has('participants.data', 1)->where('participants.data.0.status', $status)->where('participants.data.0.net_minor', $amount)
            ->missing('participants.data.0.user_id')->missing('participants.data.0.name')->missing('participants.data.0.email'));
    }
    $this->get('/workspaces/'.($org + 5)."/campaigns/$id/participants")->assertNotFound();
    $this->actingAs($admin)->deleteJson($join)->assertNoContent();
    $this->actingAs($organizer)->get("$roster?payment=outstanding")->assertInertia(fn (AssertableInertia $p) => $p->has('participants.data', 0));
    $this->assertDatabaseCount('contributions', 4);
});

it('claims only adjacent same-row group seats and issues the entire group atomically', function (bool $asynchronous, bool $expire) {
    [$student, $organizer, $scanner, $org] = pilotSetup();
    $secret = str_repeat('seating-fixture-', 4);
    config(['unipass.sandbox_async_tickets' => $asynchronous, 'unipass.sandbox_webhook_secret' => $secret]);
    $this->actingAs($organizer);
    $event = $this->postJson('/api/events', ['organization_id' => $org, 'title' => 'Group seats', 'slug' => 'group-seats',
        'starts_at' => now()->addDay(), 'ends_at' => now()->addDays(2),
    ])->assertCreated()->json('id');
    $category = $this->postJson("/api/events/$event/ticket-categories", ['name' => 'Group', 'price_minor' => 5000,
        'inventory' => 6, 'per_order_limit' => 4])->assertCreated()->json('id');
    $this->postJson("/api/events/$event/seating", ['count' => 6, 'seats_per_row' => 3])->assertCreated();
    $this->postJson("/api/events/$event/publish")->assertOk();
    $seat = $this->actingAs($student)->getJson("/api/events/$event/seats")->assertOk()->json('seats.0.id');
    $this->postJson("/api/events/$event/seat-holds", ['seat_id' => $seat])->assertCreated();
    $queue = "/api/ticket-categories/$category/waitlist";
    $this->actingAs($scanner)->postJson($queue, ['operation' => 'join', 'quantity' => 4])->assertUnprocessable();
    $this->postJson($queue, ['operation' => 'join', 'quantity' => 3])->assertOk()->assertJsonPath('position', 1);
    $this->actingAs($student)->postJson("/api/events/$event/seat-holds", ['seat_id' => $seat + 1])->assertConflict();
    $this->postJson($queue, ['operation' => 'join', 'quantity' => 2])->assertOk();
    $this->postJson($queue, ['operation' => 'claim'])->assertConflict();
    $this->actingAs($scanner)->postJson($queue, ['operation' => 'claim'])->assertOk()->assertJsonPath('status', 'claimed');
    $reservation = DB::table('reservations')->where('user_id', $scanner->id)->where('status', 'held')->sole();
    $this->withoutVite()->get('/wallet')->assertInertia(fn (AssertableInertia $p) => $p->has('holds', 1)
        ->where('holds.0.hold_key', $reservation->hold_key)->where('holds.0.seat_hold_key', null)
        ->where('holds.0.seat_labels', ['Seat 4', 'Seat 5', 'Seat 6']));
    $purchase = "/api/ticket-categories/$category/purchase";
    $headers = ['Idempotency-Key' => 'assigned-three-seats'];
    $body = ['quantity' => 3, 'hold_key' => $reservation->hold_key];
    $this->actingAs($student)->postJson($purchase, $body, $headers)->assertConflict();
    $result = $this->actingAs($scanner)->postJson($purchase, $body, $headers)->assertStatus($asynchronous ? 202 : 201);
    $order = $result->json('id');
    if ($asynchronous) {
        $this->assertDatabaseCount('tickets', 0);
        $payment = PaymentIntent::where('order_id', $order)->sole();
        if ($expire) {
            $this->travel(11)->minutes();
            $this->artisan('unipass:sandbox-expire-tickets')->assertSuccessful();
            $this->assertDatabaseMissing('seat_holds', ['event_id' => $event, 'user_id' => $scanner->id, 'status' => 'held']);
            $this->assertDatabaseMissing('reservations', ['event_id' => $event, 'user_id' => $scanner->id, 'status' => 'payment_held']);
        }
        $timestamp = now()->getTimestamp();
        $payload = json_encode(['id' => 'confirm-adjacent', 'type' => 'payment.confirmed', 'reference' => $payment->provider_reference,
            'amount_minor' => $payment->amount_minor, 'currency' => $payment->currency], JSON_THROW_ON_ERROR);
        $send = fn () => $this->call('POST', '/api/sandbox/webhooks/tickets', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_UNIPASS_TIMESTAMP' => (string) $timestamp,
            'HTTP_X_UNIPASS_SIGNATURE' => hash_hmac('sha256', $timestamp.'.'.$payload, $secret),
        ], $payload);
        if ($expire) {
            $send()->assertOk()->assertJsonPath('result', 'review_required');
            $this->assertDatabaseCount('tickets', 0);
            expect(DB::table('event_seats')->where(['event_id' => $event, 'status' => 'available'])->count())->toBe(6);

            return;
        }
        $send()->assertOk()->assertJsonPath('result', 'confirmed');
        $send()->assertOk()->assertJsonPath('result', 'duplicate');
    }
    $this->postJson($purchase, $body, $headers)->assertCreated()->assertJsonCount(3, 'tickets');
    $this->assertDatabaseCount('tickets', 3);
    expect(DB::table('event_seats as es')->join('seats as s', 's.id', '=', 'es.seat_id')
        ->where(['es.event_id' => $event, 'es.status' => 'booked'])->orderBy('s.row_position')->pluck('s.label')->all())
        ->toBe(['Seat 4', 'Seat 5', 'Seat 6']);
})->with([[false, false], [true, false], [true, true]]);

it('reuses a tenant layout for a draft without sharing seat availability between events', function () {
    [$student, $organizer, , $org] = pilotSetup();
    $draft = fn (string $slug, int $capacity) => $this->actingAs($organizer)->postJson('/api/events', [
        'organization_id' => $org, 'title' => $slug, 'slug' => $slug, 'capacity' => $capacity,
        'starts_at' => now()->addDay(), 'ends_at' => now()->addDays(2),
    ])->assertCreated()->json('id');
    $first = $draft('reusability-source', 6);
    $second = $draft('reusability-target', 6);
    $small = $draft('capacity-target', 2);
    $layout = $this->postJson("/api/events/$first/seating", ['count' => 6, 'seats_per_row' => 3])->assertCreated()->json('layout_id');
    $otherOrg = DB::table('organizations')->insertGetId(['name' => 'Other tenant', 'slug' => 'other-seat-tenant', 'type' => 'college']);
    $foreign = DB::table('venue_layouts')->insertGetId(['organization_id' => $otherOrg, 'name' => 'Other room', 'venue' => 'Other', 'layout' => '[]']);
    DB::table('seats')->insert(['venue_layout_id' => $foreign, 'label' => 'External seat']);
    $this->withoutVite()->get("/workspaces/$org")->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
        ->has('venueLayouts', 1)->where('venueLayouts.0.id', $layout));
    $this->postJson("/api/events/$second/seating", ['layout_id' => $foreign])->assertNotFound();
    $this->postJson("/api/events/$second/seating", ['layout_id' => $layout, 'count' => 1])->assertUnprocessable();
    $this->postJson("/api/events/$small/seating", ['layout_id' => $layout])->assertUnprocessable();
    $this->actingAs($student)->postJson("/api/events/$second/seating", ['layout_id' => $layout])->assertForbidden();
    $this->actingAs($organizer)->postJson("/api/events/$second/seating", ['layout_id' => $layout])->assertCreated()
        ->assertJsonPath('seats', 6)->assertJsonPath('layout_id', $layout);
    $this->postJson("/api/events/$second/seating", ['layout_id' => $layout])->assertConflict();
    foreach ([$first, $second] as $event) {
        $this->postJson("/api/events/$event/publish")->assertOk();
    }
    $seat = DB::table('seats')->where('venue_layout_id', $layout)->orderBy('id')->value('id');
    $this->actingAs($student)->postJson("/api/events/$first/seat-holds", ['seat_id' => $seat])->assertCreated();
    $this->postJson("/api/events/$second/seat-holds", ['seat_id' => $seat])->assertCreated();
    expect(DB::table('seat_holds')->whereIn('event_id', [$first, $second])->distinct()->count('event_seat_id'))->toBe(2);
    $this->assertDatabaseHas('audit_logs', ['organization_id' => $org, 'action' => 'event.seating.assigned', 'entity_id' => (string) $second]);
});

it('shows Kiswahili ticket conflicts and ledger labels without changing posted records', function () {
    [$student, , , $org, $event] = pilotSetup();
    $category = $event->ticketCategories()->firstOrFail();
    $checkout = $this->actingAs($student)->postJson("/api/ticket-categories/{$category->id}/purchase",
        ['quantity' => 1], ['Idempotency-Key' => 'localized-ledger-payment'])->assertCreated();
    $ref = $checkout->json('public_id');
    $this->assertDatabaseHas('ledger_transactions', ['organization_id' => $org, 'description' => 'Ticket payment '.$ref]);
    $category->update(['inventory' => 1]);
    $this->withCredentials()->withUnencryptedCookie('unipass_language', 'sw');
    $this->postJson("/api/ticket-categories/{$category->id}/reserve", ['quantity' => 1])->assertConflict()
        ->assertJsonPath('message', 'Tiketi hazipatikani.');
    $finance = User::where('email', 'finance@unipass.test')->firstOrFail();
    $this->withoutVite()->actingAs($finance)->get("/workspaces/$org")->assertOk()
        ->assertInertia(fn (AssertableInertia $p) => $p->where('ledger', fn ($entries) => collect($entries)
            ->contains(fn ($entry) => $entry['description'] === 'Malipo ya tiketi '.$ref && $entry['name'] === 'Akaunti ya mpito ya mtoa huduma')));
    $this->assertDatabaseHas('ledger_transactions', ['organization_id' => $org, 'description' => 'Ticket payment '.$ref]);
    expect(LedgerLabels::description('Ticket payment user-entered note'))->toBe('Ticket payment user-entered note');
});

it('downloads a private admission PDF for the owner and disables it after check-in', function () {
    [$student, $organizer, $scanner, , $event] = pilotSetup();
    $category = $event->ticketCategories()->firstOrFail();
    $checkout = $this->actingAs($student)->postJson("/api/ticket-categories/{$category->id}/purchase",
        ['quantity' => 1], ['Idempotency-Key' => 'pdf-ticket'])->assertCreated();
    $ticket = $checkout->json('tickets.0.public_id');
    $path = "/wallet/$ticket/ticket.pdf";
    $this->actingAs($organizer)->get($path)->assertNotFound();
    $pdf = $this->actingAs($student)->get($path)->assertOk()->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('Content-Disposition', 'attachment; filename="unipass-ticket-'.$ticket.'.pdf"');
    expect($pdf->headers->get('Cache-Control'))->toContain('no-store', 'private');
    expect($pdf->getContent())->toStartWith('%PDF-');
    $code = $this->getJson("/wallet/$ticket/code")->assertOk()->json('code');
    $this->actingAs($scanner)->postJson("/api/events/{$event->id}/scan", ['public_id' => $ticket, 'token' => $code])
        ->assertOk()->assertJsonPath('result', 'valid');
    $this->actingAs($student)->get($path)->assertConflict();
    $this->assertDatabaseCount('tickets', 1);
});

it('lets verified guests buy opted-in public events without giving them member privileges', function () {
    [, $organizer, , $org, $membersOnly] = pilotSetup();
    $guest = User::create(['name' => 'Guest fixture', 'email' => 'verified-guest@example.test', 'password' => 'unit-test-only-517']);
    $draft = fn (string $slug, array $fields = []) => $this->actingAs($organizer)->postJson('/api/events', [
        'organization_id' => $org, 'title' => $slug, 'slug' => $slug, 'allow_guests' => true,
        'starts_at' => now()->addDay(), 'ends_at' => now()->addDays(2), ...$fields,
    ]);
    $draft('guest-private', ['visibility' => 'private'])->assertUnprocessable();
    $general = $draft('guest-general')->assertCreated()->assertJsonPath('allow_guests', true)->json('id');
    $seated = $draft('guest-assigned')->assertCreated()->json('id');
    $category = fn (int $event) => $this->postJson("/api/events/$event/ticket-categories", [
        'name' => 'Public admission', 'price_minor' => 1000, 'inventory' => 4, 'per_order_limit' => 2,
    ])->assertCreated()->json('id');
    $regular = $category($general);
    $assigned = $category($seated);
    $this->postJson("/api/events/$seated/seating", ['count' => 4])->assertCreated();
    foreach ([$general, $seated] as $event) {
        $this->postJson("/api/events/$event/publish")->assertOk();
    }
    $this->patchJson("/api/events/$general", ['allow_guests' => false])->assertConflict();
    $this->actingAs($guest)->postJson("/api/ticket-categories/$regular/reserve", ['quantity' => 1])->assertForbidden()
        ->assertJsonPath('message', 'Verify your email to buy as a guest.');
    $guest->forceFill(['email_verified_at' => now()])->save();
    $this->withoutVite()->get('/')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('events', fn ($events) => collect($events)
        ->contains(fn ($event) => $event['id'] === $general && $event['ticket_access'] === 'guest')));
    $existingCategory = $membersOnly->ticketCategories()->firstOrFail()->id;
    $this->postJson("/api/ticket-categories/$existingCategory/purchase", ['quantity' => 1], ['Idempotency-Key' => 'guest-optout'])->assertForbidden();
    $this->postJson("/api/ticket-categories/$regular/waitlist", ['operation' => 'join', 'quantity' => 1])->assertForbidden();
    $this->getJson("/api/events/$general/announcements")->assertNotFound();
    $held = $this->postJson("/api/ticket-categories/$regular/reserve", ['quantity' => 1])->assertCreated()->json('hold_key');
    $ticket = $this->postJson("/api/ticket-categories/$regular/purchase", ['quantity' => 1, 'hold_key' => $held],
        ['Idempotency-Key' => 'guest-general'])->assertCreated()->json('tickets.0.public_id');
    $this->getJson("/wallet/$ticket/code")->assertOk();
    $seat = $this->getJson("/api/events/$seated/seats")->assertOk()->json('seats.0.id');
    $hold = $this->postJson("/api/events/$seated/seat-holds", ['seat_id' => $seat])->assertCreated()->json('hold_key');
    $this->postJson("/api/ticket-categories/$assigned/purchase", ['quantity' => 1, 'seat_hold_key' => $hold],
        ['Idempotency-Key' => 'guest-assigned'])->assertCreated();
    $this->assertDatabaseMissing('memberships', ['organization_id' => $org, 'user_id' => $guest->id]);
    DB::table('memberships')->insert(['organization_id' => $org, 'user_id' => $guest->id, 'status' => 'suspended']);
    $this->postJson("/api/ticket-categories/$regular/reserve", ['quantity' => 1])->assertForbidden();
});

it('requires distinct reviewers for new expense approvals and reports the amount at final approval only', function () {
    [$student, , , $org] = pilotSetup();
    $requester = User::where('email', 'finance@unipass.test')->firstOrFail();
    $first = User::where('email', 'approver@unipass.test')->firstOrFail();
    $second = User::where('email', 'final-approver@unipass.test')->firstOrFail();
    PilotRoles::grant($org, $requester->id, 'finance-approver');
    $this->travelTo(now()->timezone('Africa/Dar_es_Salaam')->startOfDay()->addDay()->addHours(11));
    $dayOne = now()->timezone('Africa/Dar_es_Salaam')->toDateString();
    $submit = fn () => $this->actingAs($requester)->postJson('/api/expenses', [
        'organization_id' => $org, 'description' => 'Room materials', 'amount_minor' => 2300,
    ])->assertCreated()->assertJsonPath('required_approvals', 2)->json('id');
    $expense = $submit();
    $url = "/api/expenses/$expense/decision";
    $approve = ['decision' => 'approved'];
    $this->postJson($url, $approve)->assertConflict();
    $this->actingAs($student)->postJson($url, $approve)->assertForbidden();
    $this->actingAs($first)->postJson($url, $approve)->assertOk()->assertJsonPath('stage', 1);
    $this->assertDatabaseHas('expenses', ['id' => $expense, 'status' => 'pending_final_approval']);
    $this->postJson($url, $approve)->assertConflict();
    $report = fn (string $day, int $amount) => $this->withoutVite()->get("/workspaces/$org/reports?from=$day&to=$day")
        ->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('metrics.Approved expenses (not disbursements)', $amount));
    $report($dayOne, 0);

    $this->travel(1)->day();
    $dayTwo = now()->timezone('Africa/Dar_es_Salaam')->toDateString();
    $this->actingAs($second)->postJson($url, $approve)->assertOk()->assertJsonPath('stage', 2);
    $this->assertDatabaseHas('expenses', ['id' => $expense, 'status' => 'approved']);
    $this->postJson($url, $approve)->assertConflict();
    $report($dayOne, 0);
    $report($dayTwo, 2300);
    $this->assertDatabaseCount('ledger_transactions', 0);

    $rejected = $submit();
    $this->actingAs($first)->postJson("/api/expenses/$rejected/decision", $approve)->assertOk();
    $this->actingAs($second)->postJson("/api/expenses/$rejected/decision", ['decision' => 'rejected'])->assertOk()->assertJsonPath('stage', 2);
    $this->assertDatabaseHas('expenses', ['id' => $rejected, 'status' => 'rejected']);
    $report($dayTwo, 2300);

    $legacy = DB::table('expenses')->insertGetId([
        'organization_id' => $org, 'created_by' => $requester->id, 'description' => 'Legacy expense',
        'amount_minor' => 1000, 'status' => 'submitted',
    ]);
    $this->actingAs($first)->postJson("/api/expenses/$legacy/decision", $approve)->assertOk()->assertJsonPath('stage', 1);
    $this->assertDatabaseHas('expenses', ['id' => $legacy, 'status' => 'approved', 'required_approvals' => 1]);
    $report($dayTwo, 3300);
});

it('lets only entitled verified administrators publish their tenant brand', function () {
    [$student, $organizer, , $org, $event] = pilotSetup();
    $admin = User::where('email', 'administrator@unipass.test')->firstOrFail();
    $other = (int) DB::table('organizations')->where('slug', 'udsm')->value('id');
    $url = "/workspaces/$org/branding";
    $payload = ['public_label' => 'CoICT Campus Events', 'palette' => 'navy'];
    $this->actingAs($student)->patchJson($url, $payload)->assertForbidden();
    $this->actingAs($organizer)->patchJson($url, $payload)->assertForbidden();
    $this->actingAs($admin)->patchJson("/workspaces/$other/branding", $payload)->assertForbidden();
    $this->patchJson($url, ['public_label' => 'Other ID', 'palette' => 'custom-css'])->assertUnprocessable();
    $this->patchJson($url, $payload)->assertOk()->assertExactJson(['label' => 'CoICT Campus Events', 'palette' => 'navy']);
    $listed = fn (array $brand) => $this->withoutVite()->get('/')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
        ->where('events', fn ($events) => collect($events)->contains(fn ($row) => $row['id'] === $event->id
            && $row['organization_brand'] === $brand && ! array_key_exists('settings', $row))));
    $listed(['label' => 'CoICT Campus Events', 'palette' => 'navy']);
    $this->assertDatabaseHas('organizations', ['id' => $org, 'name' => 'CoICT', 'slug' => 'coict']);
    $this->assertDatabaseHas('audit_logs', ['organization_id' => $org, 'action' => 'organization.branding_updated', 'actor_id' => $admin->id]);
    DB::table('subscriptions')->where('organization_id', $org)->update(['status' => 'cancelled']);
    $this->patchJson($url, $payload)->assertForbidden();
    $listed(['label' => 'CoICT', 'palette' => 'teal']);
});

it('keeps optional academic profile details encrypted, owner-only, and in the private export', function () {
    [$student, $organizer] = pilotSetup();
    $url = '/settings/profile';
    $payload = ['programme' => 'Computer Science fixture', 'study_year' => 3];
    $this->get($url)->assertRedirect('/login');
    $this->actingAs($student)->patchJson($url, [...$payload, 'study_year' => 13])->assertUnprocessable();
    $this->patchJson($url, $payload)->assertOk()->assertExactJson($payload);
    $row = DB::table('academic_profiles')->where('user_id', $student->id)->sole();
    expect($row->programme)->not->toBe($payload['programme']);
    expect($row->study_year)->not->toBe('3');
    $response = $this->withoutVite()->get($url)->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
        ->component('AcademicProfile')->where('profile.programme', $payload['programme'])->where('profile.study_year', 3));
    expect($response->headers->get('Cache-Control'))->toContain('private', 'no-store');
    $other = $this->actingAs($organizer)->get($url)->assertOk()->assertInertia(fn (AssertableInertia $p) => $p
        ->where('profile.programme', null)->where('profile.study_year', null));
    expect($other->getContent())->not->toContain($payload['programme']);
    $export = $this->actingAs($student)->post('/account/privacy/export', ['password' => 'ChangeMe123!'])->assertOk();
    expect(json_decode($export->streamedContent(), true)['profile']['academic'])->toBe($payload);
    $this->patchJson($url, ['programme' => null, 'study_year' => null])->assertOk();
    $this->assertDatabaseHas('academic_profiles', ['user_id' => $student->id, 'programme' => null, 'study_year' => null]);
});
