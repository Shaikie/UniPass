<?php

use App\Domain\Organizations\ManageInstitutions;
use App\Domain\Organizations\PilotRoles;
use App\Domain\Payments\PaymentGateway;
use App\Http\Controllers\MarketplaceController;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;

uses(RefreshDatabase::class);

it('allows moderated tenant listings and stock-safe pickup holds without collecting money', function () {
    $org = Organization::create(['slug' => 'market-campus', 'name' => 'Market campus', 'type' => 'campus']);
    $away = Organization::create(['slug' => 'other-campus', 'name' => 'Other campus', 'type' => 'campus']);
    $make = function (string $email) use ($org, $away): User {
        $user = User::create(['name' => $email, 'email' => $email, 'password' => 'sandbox-test-password']);
        $user->markEmailAsVerified();
        foreach ([$org, $away] as $organization) {
            DB::table('memberships')->insert(['user_id' => $user->id, 'organization_id' => $organization->id, 'status' => 'active']);
        }

        return $user;
    };
    $vendor = $make('vendor@example.test');
    $moderator = $make('moderator@example.test');
    $buyer = $make('buyer@example.test');
    PilotRoles::grant($org->id, $vendor->id, 'market-moderator');
    PilotRoles::grant($org->id, $moderator->id, 'market-moderator');
    PilotRoles::grant($away->id, $moderator->id, 'market-moderator');
    $base = "/workspaces/$org->id/marketplace";
    $other = "/workspaces/$away->id/marketplace";
    $this->actingAs($vendor)->postJson("$base/vendors", ['name' => 'Student shop'])->assertForbidden();
    $plans = app(ManageInstitutions::class);
    $plans->setPlan($org, 'campus', null);
    $plans->setPlan($away, 'campus', null);
    $vendorId = $this->postJson("$base/vendors", ['name' => 'Student shop'])->assertCreated()->json('id');
    $this->postJson("$base/moderate/vendor/$vendorId", ['decision' => 'approved'])->assertForbidden();
    $this->actingAs($moderator)->postJson("$other/moderate/vendor/$vendorId", ['decision' => 'approved'])->assertNotFound();
    $this->postJson("$base/moderate/vendor/$vendorId", ['decision' => 'approved'])->assertNoContent();
    $offer = $this->actingAs($vendor)->postJson("$base/offers", ['name' => 'Club shirt', 'description' => 'At the campus stand', 'unit_price' => 10000, 'stock' => 1])->assertCreated()->json('id');
    $this->actingAs($buyer)->withoutVite()->get($base)->assertHeader('Cache-Control', 'no-store, private')->assertInertia(fn (AssertableInertia $page) => $page->component('Marketplace')->has('catalog.data', 0));
    $this->actingAs($moderator)->postJson("$base/moderate/offer/$offer", ['decision' => 'approved'])->assertNoContent();
    $key = ['Idempotency-Key' => 'marketplace-request-1'];
    $new = ['Idempotency-Key' => 'marketplace-request-2'];
    $this->actingAs($buyer)->postJson("$other/offers/$offer/reserve", ['quantity' => 1], $key)->assertNotFound();
    $code = $this->postJson("$base/offers/$offer/reserve", ['quantity' => 1], $key)->assertCreated()->json('code');
    $this->postJson("$base/offers/$offer/reserve", ['quantity' => 1], $key)->assertCreated()->assertJsonPath('code', $code);
    $this->postJson("$base/offers/$offer/reserve", ['quantity' => 1], $new)->assertConflict()->assertJsonPath('message', 'There is not enough stock.');
    $this->withCredentials()->withUnencryptedCookie('unipass_language', 'sw')->postJson("$base/offers/$offer/reserve", ['quantity' => 1], $new)
        ->assertConflict()->assertJsonPath('message', 'Bidhaa zilizopo hazitoshi.');
    $this->withUnencryptedCookie('unipass_language', 'en');
    $this->patchJson("$base/reservations/$code", ['action' => 'fulfill'])->assertForbidden();
    $this->patchJson("$base/reservations/$code", ['action' => 'cancel'])->assertNoContent();
    $pickup = $this->postJson("$base/offers/$offer/reserve", ['quantity' => 1], $new)->assertCreated()->json('code');
    $this->actingAs($vendor)->patchJson("$base/reservations/$pickup", ['action' => 'fulfill'])->assertNoContent();
    $this->assertDatabaseHas('market_reservations', ['public_code' => $pickup, 'status' => 'fulfilled']);
    $this->assertDatabaseCount('payment_intents', 0);
});

it('requires a valid buyer, confirmed amount and live hold for sandbox vendor ledger allocation', function () {
    config(['unipass.payment_mode' => 'sandbox', 'unipass.market_sandbox_checkout' => true]);
    $org = Organization::create(['slug' => 'checkout-campus', 'name' => 'Checkout campus', 'type' => 'campus']);
    $away = Organization::create(['slug' => 'away-campus', 'name' => 'Away campus', 'type' => 'campus']);
    foreach ([$org, $away] as $tenant) {
        app(ManageInstitutions::class)->setPlan($tenant, 'campus', null);
    }
    $make = function (string $role) use ($org, $away): User {
        $user = User::create(['name' => $role, 'email' => "$role@market.example.test", 'password' => 'sandbox-test-password']);
        $user->markEmailAsVerified();
        foreach ([$org, $away] as $tenant) {
            DB::table('memberships')->insert(['user_id' => $user->id, 'organization_id' => $tenant->id, 'status' => 'active']);
        }

        return $user;
    };
    $vendor = $make('vendor');
    $buyer = $make('buyer');
    $outsider = $make('other-vendor');
    $vendorId = DB::table('market_vendors')->insertGetId(['organization_id' => $org->id, 'user_id' => $vendor->id, 'name' => 'Verified seller', 'status' => 'approved']);
    $offer = DB::table('market_offers')->insertGetId(['organization_id' => $org->id, 'vendor_id' => $vendorId,
        'name' => 'Shirt', 'description' => 'Pick up from seller', 'unit_price' => 10000, 'stock' => 1, 'status' => 'approved']);
    $old = ['Idempotency-Key' => 'market-checkout-expired'];
    $next = ['Idempotency-Key' => 'market-checkout-newer'];
    $different = ['Idempotency-Key' => 'market-checkout-other'];
    $base = "/workspaces/$org->id/marketplace";
    $this->actingAs($buyer);
    $expired = $this->postJson("$base/offers/$offer/reserve", ['quantity' => 1], $old)->assertCreated()->json('code');
    $this->travel(25)->hours();
    $this->postJson("$base/reservations/$expired/checkout", ['expected_total_minor' => 10000], $old)->assertConflict();
    $code = $this->postJson("$base/offers/$offer/reserve", ['quantity' => 1], $next)->assertCreated()->json('code');
    $path = "$base/reservations/$code";
    $this->postJson("/workspaces/$away->id/marketplace/reservations/$code/checkout", ['expected_total_minor' => 10000], $next)->assertNotFound();
    $this->actingAs($outsider)->postJson("$path/checkout", ['expected_total_minor' => 10000], $next)->assertNotFound();
    config(['unipass.market_sandbox_checkout' => false]);
    $this->actingAs($buyer)->postJson("$path/checkout", ['expected_total_minor' => 10000], $next)->assertNotFound();
    $this->actingAs($vendor)->patchJson($path, ['action' => 'fulfill'])->assertConflict();
    config(['unipass.market_sandbox_checkout' => true]);
    $this->actingAs($buyer)->postJson("$path/checkout", ['expected_total_minor' => 9999], $next)->assertConflict();
    $gateway = $this->mock(PaymentGateway::class);
    $gateway->shouldReceive('initiate')->once()->andReturn(['provider' => 'sandbox', 'reference' => 'unexpected']);
    $gateway->shouldReceive('confirmed')->once()->andReturnFalse();
    $this->postJson("$path/checkout", ['expected_total_minor' => 10000], $next)->assertStatus(503);
    $this->assertDatabaseCount('market_payments', 0);
    $this->assertDatabaseCount('ledger_entries', 0);
    $this->app->forgetInstance(PaymentGateway::class);
    $this->app->forgetInstance(MarketplaceController::class);
    $this->postJson("$path/checkout", ['expected_total_minor' => 10000], $next)->assertOk()->assertJsonPath('status', 'paid');
    $this->postJson("$path/checkout", ['expected_total_minor' => 10000], $next)->assertOk();
    $this->postJson("$path/checkout", ['expected_total_minor' => 10000], $different)->assertConflict();
    $this->patchJson($path, ['action' => 'cancel'])->assertConflict();
    $this->travel(25)->hours();
    $this->postJson("$base/offers/$offer/reserve", ['quantity' => 1], $different)->assertConflict();
    $this->actingAs($outsider)->patchJson($path, ['action' => 'fulfill'])->assertForbidden();
    $this->actingAs($vendor)->patchJson($path, ['action' => 'fulfill'])->assertNoContent();
    $this->assertDatabaseCount('market_payments', 1);
    $this->assertDatabaseCount('ledger_entries', 2);
    $this->assertDatabaseHas('market_reservations', ['public_code' => $code, 'status' => 'fulfilled']);
    $reservationId = DB::table('market_reservations')->where('public_code', $code)->value('id');
    $audit = DB::table('audit_logs')->where([
        'organization_id' => $org->id, 'action' => 'market.reservation.fulfilled', 'entity_id' => (string) $reservationId,
    ])->firstOrFail();
    expect(json_decode($audit->before, true))->toBe(['status' => 'paid'])
        ->and(json_decode($audit->after, true))->toBe(['status' => 'fulfilled']);
    $this->assertDatabaseHas('ledger_accounts', ['organization_id' => $org->id, 'code' => "MARKET_VENDOR_$vendorId", 'type' => 'liability']);
});

it('reverses only uncollected paid reservations once and only by independent tenant approval', function () {
    config(['unipass.payment_mode' => 'sandbox', 'unipass.market_sandbox_checkout' => true]);
    $org = Organization::create(['slug' => 'refund-campus', 'name' => 'Refund campus', 'type' => 'campus']);
    $away = Organization::create(['slug' => 'foreign-finance', 'name' => 'Foreign finance', 'type' => 'campus']);
    app(ManageInstitutions::class)->setPlan($org, 'campus', null);
    $make = function (string $role, Organization $scope): User {
        $user = User::create(['name' => $role, 'email' => "$role@market-refund.example.test", 'password' => 'sandbox-test-password']);
        $user->markEmailAsVerified();
        DB::table('memberships')->insert(['user_id' => $user->id, 'organization_id' => $scope->id, 'status' => 'active']);
        PilotRoles::grant($scope->id, $user->id, 'finance-approver');

        return $user;
    };
    $vendor = $make('vendor', $org);
    $buyer = $make('buyer', $org);
    $approver = $make('approver', $org);
    $foreign = $make('foreign', $away);
    $vendorId = DB::table('market_vendors')->insertGetId(['organization_id' => $org->id, 'user_id' => $vendor->id, 'name' => 'Verified vendor', 'status' => 'approved']);
    $offer = DB::table('market_offers')->insertGetId(['organization_id' => $org->id, 'vendor_id' => $vendorId,
        'name' => 'Pack', 'description' => 'Pickup', 'unit_price' => 800, 'stock' => 1, 'status' => 'approved']);
    $base = "/workspaces/$org->id/marketplace";
    $first = ['Idempotency-Key' => 'market-refund-checkout-1'];
    $second = ['Idempotency-Key' => 'market-refund-checkout-2'];
    $this->actingAs($buyer);
    $code = $this->postJson("$base/offers/$offer/reserve", ['quantity' => 1], $first)->assertCreated()->json('code');
    $path = "$base/reservations/$code";
    $this->postJson("$path/refund")->assertNotFound();
    $this->postJson("$path/checkout", ['expected_total_minor' => 800], $first)->assertOk();
    $refundId = $this->postJson("$path/refund")->assertCreated()->assertJsonPath('status', 'requested')->json('id');
    $this->postJson("$path/refund")->assertCreated()->assertJsonPath('id', $refundId);
    $decision = "$base/refunds/$refundId/decision";
    $approve = ['decision' => 'approved'];
    $this->postJson($decision, $approve)->assertForbidden();
    $this->actingAs($vendor)->postJson($decision, $approve)->assertForbidden();
    $this->patchJson($path, ['action' => 'fulfill'])->assertConflict();
    $this->actingAs($foreign)->postJson($decision, $approve)->assertForbidden();
    $this->postJson("/workspaces/$away->id/marketplace/refunds/$refundId/decision", $approve)->assertNotFound();
    $gateway = $this->mock(PaymentGateway::class);
    $gateway->shouldReceive('refund')->once()->andReturnNull();
    $this->actingAs($approver)->postJson($decision, $approve)->assertStatus(503);
    $this->assertDatabaseHas('market_refunds', ['id' => $refundId, 'status' => 'requested']);
    $this->assertDatabaseCount('ledger_entries', 2);
    $this->app->forgetInstance(PaymentGateway::class);
    $this->actingAs($approver)->postJson($decision, $approve)->assertOk()->assertJsonPath('status', 'completed');
    $this->postJson($decision, $approve)->assertOk();
    $this->postJson($decision, ['decision' => 'rejected'])->assertConflict();
    $this->assertDatabaseHas('market_reservations', ['public_code' => $code, 'status' => 'refunded']);
    $vendorAccount = DB::table('ledger_accounts')->where(['organization_id' => $org->id, 'code' => "MARKET_VENDOR_$vendorId"])->value('id');
    $this->assertDatabaseHas('ledger_entries', ['ledger_account_id' => $vendorAccount, 'amount_minor' => 800, 'direction' => 'credit']);
    $this->assertDatabaseHas('ledger_entries', ['ledger_account_id' => $vendorAccount, 'amount_minor' => 800, 'direction' => 'debit']);
    $this->assertDatabaseCount('ledger_entries', 4);
    $resold = $this->actingAs($buyer)->postJson("$base/offers/$offer/reserve", ['quantity' => 1], $second)->assertCreated()->json('code');
    $this->postJson("$base/reservations/$resold/checkout", ['expected_total_minor' => 800], $second)->assertOk();
    $this->actingAs($vendor)->patchJson("$base/reservations/$resold", ['action' => 'fulfill'])->assertNoContent();
    $this->actingAs($buyer)->postJson("$base/reservations/$resold/refund")->assertConflict();
    DB::table('market_offers')->where('id', $offer)->update(['stock' => 2]);
    $third = ['Idempotency-Key' => 'market-refund-checkout-3'];
    $unused = $this->postJson("$base/offers/$offer/reserve", ['quantity' => 1], $third)->assertCreated()->json('code');
    $this->postJson("$base/reservations/$unused/checkout", ['expected_total_minor' => 800], $third)->assertOk();
    $rejectedId = $this->postJson("$base/reservations/$unused/refund")->assertCreated()->json('id');
    $this->actingAs($approver)->postJson("$base/refunds/$rejectedId/decision", ['decision' => 'rejected'])->assertOk()->assertJsonPath('status', 'rejected');
    $this->actingAs($vendor)->patchJson("$base/reservations/$unused", ['action' => 'fulfill'])->assertNoContent();
    $this->assertDatabaseCount('ledger_entries', 8);

    $day = now('Africa/Dar_es_Salaam')->toDateString();
    $statement = "kind,reference,amount_minor,currency,provider_fee_minor\n";
    foreach (DB::table('market_payments')->where('organization_id', $org->id)->get() as $payment) {
        $statement .= "charge,$payment->provider_reference,800,TZS,0\n";
    }
    $reference = DB::table('market_refunds')->where('id', $refundId)->value('provider_reference');
    $statement .= "refund,$reference,800,TZS,0\n";
    $base = "/workspaces/$org->id/sandbox-settlements";
    $draft = ['reference' => 'market-closed-1', 'scope' => 'marketplace', 'from' => $day, 'to' => $day, 'statement' => $statement];
    $this->travel(1)->day();
    $this->actingAs($buyer)->postJson($base, [...$draft, 'scope' => 'checkout'])->assertUnprocessable();
    $batch = $this->postJson($base, $draft)->assertCreated()->assertJsonPath('scope', 'marketplace')
        ->assertJsonPath('amount_minor', 1600)->json('id');
    $this->postJson($base, [...$draft, 'reference' => 'same-market-window'])->assertConflict();
    $this->postJson("$base/$batch/decision", ['decision' => 'approve'])->assertForbidden();
    $ledger = $this->actingAs($approver)->postJson("$base/$batch/decision", ['decision' => 'approve'])->assertOk()
        ->assertJsonPath('status', 'posted')->json('ledger_transaction_id');
    $this->postJson("$base/$batch/decision", ['decision' => 'approve'])->assertOk()->assertJsonPath('ledger_transaction_id', $ledger);
    $this->assertDatabaseHas('ledger_entries', ['ledger_transaction_id' => $ledger, 'amount_minor' => 1600, 'direction' => 'debit']);
    $this->assertDatabaseHas('ledger_entries', ['ledger_transaction_id' => $ledger, 'amount_minor' => 1600, 'direction' => 'credit']);
    $this->assertDatabaseCount('ledger_entries', 10);
    $this->travelBack();
});
