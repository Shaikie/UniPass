<?php

use App\Domain\Fees\CheckoutFees;
use App\Domain\Payments\VerifyPaymentRecords;
use App\Domain\Ticketing\PurchaseTicket;
use App\Models\Campaign;
use App\Models\Event;
use App\Models\Organization;
use App\Models\TicketCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('compares checkout records without modifying payment data or scanning another tenant', function () {
    config(['unipass.payment_mode' => 'sandbox']);
    $org = Organization::create(['slug' => 'reconcile-college', 'name' => 'Reconcile college', 'type' => 'college']);
    $other = Organization::create(['slug' => 'unrelated-college', 'name' => 'Unrelated college', 'type' => 'college']);
    $user = User::create(['name' => 'Test buyer', 'email' => 'reconcile@example.test', 'password' => 'synthetic-only-password']);
    $event = Event::create([
        'organization_id' => $org->id, 'title' => 'Sample event', 'slug' => 'sample-event',
        'starts_at' => now()->addDay(), 'ends_at' => now()->addDays(2), 'status' => 'published', 'visibility' => 'public',
    ]);
    $category = TicketCategory::create(['event_id' => $event->id, 'name' => 'Regular', 'price_minor' => 1000, 'currency' => 'TZS', 'inventory' => 5]);
    $order = app(PurchaseTicket::class)->execute($user->id, $category->refresh(), 1, 'reconcile-ticket');
    $campaign = Campaign::create(['organization_id' => $org->id, 'title' => 'Sample fund', 'status' => 'published', 'currency' => 'TZS']);
    app(CheckoutFees::class)->set($org, ['operation' => 'contribution', 'basis_points' => 500, 'minimum_minor' => 0, 'payer' => 'organizer']);
    $donation = $this->actingAs($user)->postJson("/api/campaigns/$campaign->id/contribute", ['amount_minor' => 2000], ['Idempotency-Key' => 'reconcile-donation'])
        ->assertCreated()->json();
    $this->artisan('unipass:payments-verify', ['organization' => $org->slug])->assertSuccessful();
    $this->artisan('unipass:payments-verify', ['organization' => 'missing'])->assertExitCode(2);

    $otherPayment = DB::table('payment_intents')->insertGetId([
        'organization_id' => $other->id, 'order_id' => $order->id, 'status' => 'confirmed', 'amount_minor' => 1050,
        'fee_minor' => 50, 'net_minor' => 1000, 'provider_reference' => 'synthetic-foreign', 'idempotency_key' => 'synthetic-foreign',
    ]);
    $verify = app(VerifyPaymentRecords::class);
    expect($verify->issues($org->id))->toBe([])
        ->and($verify->issues($other->id)[0]['id'])->toBe($otherPayment);

    $p = DB::table('payment_intents')->where('organization_id', $org->id)->where('order_id', $order->id)->first();
    DB::table('payment_intents')->where('id', $p->id)->update(['status' => 'refunded']);
    DB::table('orders')->where('id', $order->id)->update(['status' => 'refunded']);
    DB::table('payment_intents')->where('contribution_id', $donation['id'])->update(['status' => 'pending']);
    expect($verify->issues($org->id))->toBe([
        ['type' => 'payment', 'id' => (int) $p->id, 'issue' => 'Refund does not have a matching completed record and provider reference'],
        ['type' => 'contributions', 'id' => (int) $donation['id'], 'issue' => 'Checkout does not have exactly one settled payment'],
    ])->and($verify->issues($org->id, 1))->toHaveCount(1);
    $this->artisan('unipass:payments-verify', ['organization' => $org->slug])->assertExitCode(1);
    $this->assertDatabaseHas('payment_intents', ['id' => $p->id, 'status' => 'refunded']);
    $this->assertDatabaseHas('contributions', ['id' => $donation['id'], 'status' => 'confirmed']);
});
