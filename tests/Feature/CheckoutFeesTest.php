<?php

use App\Domain\Fees\CheckoutFees;
use App\Models\Campaign;
use App\Models\Event;
use App\Models\Organization;
use App\Models\TicketCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;

uses(RefreshDatabase::class);

it('exposes a tenant checkout quote and rejects a stale quote before posting a payment', function () {
    config(['unipass.payment_mode' => 'sandbox']);
    $organization = Organization::create(['name' => 'Fee college', 'slug' => 'fee-college', 'type' => 'college']);
    $other = Organization::create(['name' => 'Unrelated college', 'slug' => 'other-college', 'type' => 'college']);
    $student = User::create(['name' => 'Test buyer', 'email' => 'fees@example.test', 'password' => 'synthetic-only-password']);
    DB::table('memberships')->insert(['organization_id' => $organization->id, 'user_id' => $student->id, 'status' => 'active']);
    $event = Event::create([
        'organization_id' => $organization->id, 'title' => 'Test tickets', 'slug' => 'test-tickets',
        'starts_at' => now()->addDay(), 'ends_at' => now()->addDays(2), 'status' => 'published', 'visibility' => 'public',
    ]);
    $ticket = TicketCategory::create(['event_id' => $event->id, 'name' => 'Regular', 'price_minor' => 750, 'currency' => 'TZS', 'inventory' => 5, 'per_order_limit' => 2]);
    $fees = app(CheckoutFees::class);
    $this->artisan('unipass:fee-set', [
        'organization' => $organization->slug, 'operation' => 'ticket', 'basis_points' => '1000',
        '--payer' => 'organizer', '--minimum' => '100',
    ])->assertExitCode(0);
    expect($fees->settings($other->id, 'ticket')['basis_points'])->toBe(500);
    expect($fees->quote(0, $fees->settings($organization->id, 'ticket'))['fee_minor'])->toBe(0);
    $this->withoutVite()->get('/')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('events.0.checkout_fee.payer', 'organizer')->where('events.0.checkout_fee.minimum_minor', 100));
    $headers = ['Idempotency-Key' => 'for-test-fees-1'];
    $path = "/api/ticket-categories/$ticket->id/purchase";
    $this->actingAs($student)->postJson($path, ['quantity' => 1, 'expected_total_minor' => 850], $headers)->assertConflict();
    $this->assertDatabaseCount('payment_intents', 0);
    $order = $this->postJson($path, ['quantity' => 1, 'expected_total_minor' => 750], $headers)->assertCreated()->assertJsonPath('total_minor', 750)->json();
    expect($order['fee_minor'])->toBe(100);
    $payment = DB::table('payment_intents')->where('order_id', $order['id'])->first();
    expect((int) $payment->net_minor)->toBe(650);
    expect((int) DB::table('ledger_entries as e')->join('ledger_accounts as a', 'a.id', '=', 'e.ledger_account_id')
        ->where('a.organization_id', $organization->id)->where('a.code', 'ORGANIZER_FUNDS')->where('e.direction', 'credit')->sum('e.amount_minor'))->toBe(650);
});

it('distinguishes the donation amount from buyer fees and balances the contribution', function () {
    config(['unipass.payment_mode' => 'sandbox']);
    $organization = Organization::create(['name' => 'Contribution college', 'slug' => 'fee-donations', 'type' => 'college']);
    $student = User::create(['name' => 'Test donor', 'email' => 'fee-donations@example.test', 'password' => 'synthetic-only-password']);
    $campaign = Campaign::create(['organization_id' => $organization->id, 'title' => 'Test drive', 'status' => 'published', 'currency' => 'TZS']);
    app(CheckoutFees::class)->set($organization, ['operation' => 'contribution', 'basis_points' => 200, 'minimum_minor' => 0, 'payer' => 'buyer']);
    $record = $this->actingAs($student)->postJson("/api/campaigns/$campaign->id/contribute", [
        'amount_minor' => 2000, 'expected_total_minor' => 2040,
    ], ['Idempotency-Key' => 'for-test-donation-1'])->assertCreated()->assertJsonPath('amount_minor', 2000)->json();
    $payment = DB::table('payment_intents')->where('contribution_id', $record['id'])->first();
    expect((int) $payment->amount_minor)->toBe(2040)
        ->and((int) $payment->fee_minor)->toBe(40)
        ->and((int) $payment->net_minor)->toBe(2000);
    expect((int) DB::table('ledger_entries')->where('direction', 'credit')->sum('amount_minor'))->toBe(2040)
        ->and((int) DB::table('ledger_entries')->where('direction', 'debit')->sum('amount_minor'))->toBe(2040);
});
