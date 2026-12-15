<?php

use App\Domain\Organizations\PilotRoles;
use App\Models\Event;
use App\Models\Organization;
use App\Models\TicketCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('scopes promo offers and recalculates the exact discount and fee under an expiring quota', function () {
    config(['unipass.payment_mode' => 'sandbox', 'unipass.sandbox_async_tickets' => true]);
    $org = Organization::create(['name' => 'Promo college', 'slug' => 'promo-college', 'type' => 'college']);
    $event = Event::create(['organization_id' => $org->id, 'title' => 'Promo event', 'slug' => 'promo-event', 'status' => 'published',
        'starts_at' => now()->addDay(), 'ends_at' => now()->addDays(2)]);
    $category = TicketCategory::create(['event_id' => $event->id, 'name' => 'Regular', 'inventory' => 3, 'price_minor' => 1000, 'per_order_limit' => 3]);
    foreach (['buyer', 'organizer', 'outsider'] as $name) {
        $users[$name] = User::create(['name' => $name, 'email' => $name.'@promo.example.test', 'password' => 'test-password']);
        if ($name !== 'outsider') {
            DB::table('memberships')->insert(['organization_id' => $org->id, 'user_id' => $users[$name]->id, 'status' => 'active']);
        }
    }
    PilotRoles::grant($org->id, $users['organizer']->id, 'organizer');
    $manage = "/api/events/$event->id/promotions";
    $params = ['operation' => 'create', 'code' => 'SAVE25', 'basis_points' => 2500, 'max_orders' => 1,
        'starts_at' => now()->subMinute()->toIso8601String(), 'expires_at' => now()->addHour()->toIso8601String()];
    $this->actingAs($users['buyer'])->postJson($manage, $params)->assertForbidden();
    $this->actingAs($users['organizer'])->postJson($manage, $params)->assertCreated();
    $url = "/api/ticket-categories/$category->id";
    $preview = ['code' => 'save25', 'quantity' => 1];
    $this->actingAs($users['outsider'])->postJson("$url/promo-quote", $preview)->assertForbidden();
    $this->actingAs($users['buyer'])->postJson("$url/promo-quote", $preview)->assertOk()->assertJsonPath('discount_minor', 250)->assertJsonPath('total_minor', 788);
    $request = ['quantity' => 1, 'promo_code' => 'save25'];
    $purchase = fn ($key, $data) => $this->postJson("$url/purchase", $data, ['Idempotency-Key' => $key]);
    $purchase('no-price', $request)->assertUnprocessable();
    $purchase('stale', $request + ['expected_total_minor' => 789])->assertConflict();
    $pending = $purchase('initial', $request + ['expected_total_minor' => 788])->assertAccepted()->json('id');
    $purchase('initial', $request + ['expected_total_minor' => 788])->assertAccepted()->assertJsonPath('id', $pending);
    $purchase('initial', ['quantity' => 1, 'expected_total_minor' => 788])->assertConflict();
    $this->postJson("$url/promo-quote", $preview)->assertConflict();
    $this->travel(11)->minutes();
    $this->artisan('unipass:sandbox-expire-tickets')->assertSuccessful();
    config(['unipass.sandbox_async_tickets' => false]);
    $paid = $purchase('after-expiry', $request + ['expected_total_minor' => 788])->assertCreated()->assertJsonPath('status', 'paid')->json('id');
    $this->assertDatabaseHas('orders', ['id' => $paid, 'subtotal_minor' => 750, 'fee_minor' => 38, 'total_minor' => 788]);
    $this->assertDatabaseHas('ticket_promo_redemptions', ['order_id' => $paid, 'discount_minor' => 250]);
    $this->assertDatabaseHas('payment_intents', ['order_id' => $paid, 'net_minor' => 750, 'amount_minor' => 788]);
    $this->postJson("$url/promo-quote", $preview)->assertConflict();
    $this->actingAs($users['organizer'])->postJson($manage, ['operation' => 'disable', 'code' => 'SAVE25'])->assertNoContent();
    $this->assertDatabaseHas('audit_logs', ['action' => 'ticket_promo.disabled', 'organization_id' => $org->id]);
});
