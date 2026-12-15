<?php

use App\Domain\Ledger\PilotAccounts;
use App\Domain\Ledger\PostLedgerTransaction;
use App\Http\Controllers\MfaController;
use App\Models\Organization;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;

uses(RefreshDatabase::class);

it('requires a distinct MFA-backed platform finance grant and shows ledger commission separately from pending quotes', function () {
    config(['unipass.demo_seed' => true]);
    $this->seed(DatabaseSeeder::class);
    $org = Organization::where('slug', 'coict')->firstOrFail();
    $staff = User::where('email', 'finance@unipass.test')->firstOrFail();
    $accounts = app(PilotAccounts::class)->forOrganization($org->id, 'TZS');
    app(PostLedgerTransaction::class)->execute($org->id, 'Fee', $accounts['CASH_CLEARING'], $accounts['PLATFORM_REVENUE'], 1000, 'TZS');
    app(PostLedgerTransaction::class)->execute($org->id, 'Reversal', $accounts['PLATFORM_REVENUE'], $accounts['CASH_CLEARING'], 200, 'TZS');
    foreach ([['new', 60, now()->addHour()], ['expired', 90, now()->subHour()]] as [$key, $fee, $expiry]) {
        DB::table('payment_intents')->insert(['organization_id' => $org->id, 'idempotency_key' => $key, 'status' => 'pending', 'amount_minor' => 1000, 'fee_minor' => $fee, 'expires_at' => $expiry]);
    }
    $this->withoutVite()->actingAs($staff)->get('/platform/revenue')->assertForbidden();
    $this->artisan('unipass:platform-finance', ['user_id' => $staff->id, 'action' => 'grant'])->assertExitCode(1);
    $staff->forceFill(['mfa_enabled_at' => now()])->save();
    $this->withSession([MfaController::RECENT => $staff->id])->get('/platform/revenue')->assertForbidden();
    $this->artisan('unipass:platform-finance', ['user_id' => $staff->id, 'action' => 'grant'])->assertSuccessful();
    $this->get('/platform/revenue')->assertInertia(fn (AssertableInertia $page) => $page->component('PlatformRevenue')
        ->where('posted.0.earned', '1000')->where('posted.0.reversed', '200')->where('posted.0.net', '800')->where('pending.0.quoted', '60'));
    $this->artisan('unipass:platform-finance', ['user_id' => $staff->id, 'action' => 'revoke'])->assertSuccessful();
    $this->get('/platform/revenue')->assertForbidden();
    $this->assertDatabaseHas('audit_logs', ['action' => 'platform.finance.grant']);
});

it('makes tenant event analytics available to tenant staff only, without attendee identities', function () {
    config(['unipass.demo_seed' => true]);
    $this->seed(DatabaseSeeder::class);
    $org = Organization::where('slug', 'coict')->firstOrFail();
    $university = Organization::where('slug', 'udsm')->firstOrFail();
    $student = User::where('email', 'demo@unipass.test')->firstOrFail();
    $organizer = User::where('email', 'organizer@unipass.test')->firstOrFail();
    $this->withoutVite()->actingAs($student)->get("/workspaces/$org->id/analytics")->assertForbidden();
    $this->actingAs($organizer)->get("/workspaces/$university->id/analytics")->assertForbidden();
    $this->get("/workspaces/$org->id/analytics")->assertInertia(fn (AssertableInertia $page) => $page->component('TenantAnalytics')
        ->has('events', 1)->where('events.0.title', 'CoICT Innovation Week')->missing('events.0.user_id')->missing('events.0.revenue'));
});
