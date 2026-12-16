<?php

use App\Domain\Organizations\PilotRoles;
use App\Models\Campaign;
use App\Models\Organization;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;

uses(RefreshDatabase::class);

it('rounds installments without losing money and only counts individually confirmed payments', function () {
    config(['unipass.payment_mode' => 'sandbox']);
    $organization = Organization::create(['slug' => 'pledge', 'name' => 'Pledge college', 'type' => 'college']);
    $campaign = Campaign::create(['organization_id' => $organization->id, 'title' => 'Contribution campaign', 'status' => 'published', 'currency' => 'TZS']);
    $owner = User::create(['name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'fixture-password']);
    $foreign = User::create(['name' => 'Other', 'email' => 'other@example.test', 'password' => 'fixture-password']);
    $url = "/api/campaigns/$campaign->id/schedules";
    $input = ['kind' => 'installments', 'count' => 3, 'amount_minor' => 1000, 'key' => 'test-stable-key'];
    $id = $this->actingAs($owner)->postJson($url, $input)->assertCreated()->json('id');
    $this->postJson($url, $input)->assertOk()->assertJsonPath('id', $id);
    $this->postJson($url, [...$input, 'count' => 4])->assertConflict();
    $items = DB::table('contribution_installments')->where('contribution_schedule_id', $id)->orderBy('sequence')->get();
    expect($items->map(fn ($item) => (int) $item->amount_minor)->all())->toBe([334, 333, 333]);
    $this->assertDatabaseCount('contributions', 0);
    $this->withoutVite()->get('/contribution-schedules')->assertInertia(fn (AssertableInertia $p) => $p->component('ContributionSchedules')->has('plans.data', 1));
    $pay = fn (int $index) => "/contribution-schedules/$id/installments/{$items[$index]->id}/pay";
    $this->actingAs($foreign)->postJson($pay(0), ['expected_total_minor' => 334])->assertNotFound();
    $this->actingAs($owner)->postJson($pay(1), ['expected_total_minor' => 333])->assertConflict();
    $this->postJson($pay(0), ['expected_total_minor' => 335])->assertConflict();
    $this->postJson($pay(0), ['expected_total_minor' => 334])->assertCreated()->assertJsonPath('status', 'confirmed');
    $this->postJson($pay(0), ['expected_total_minor' => 334])->assertOk();
    $this->travel(8)->days();
    $this->deleteJson("/contribution-schedules/$id")->assertNoContent();
    $this->postJson($pay(1), ['expected_total_minor' => 333])->assertConflict();
    $this->assertDatabaseCount('contributions', 1);
    $this->assertDatabaseHas('contributions', ['organization_id' => $organization->id, 'user_id' => $owner->id, 'status' => 'confirmed', 'amount_minor' => 334]);
});

it('handles fixed monthly commitments and an async sandbox payment does not duplicate', function () {
    config(['unipass.payment_mode' => 'sandbox', 'unipass.sandbox_async_contributions' => true]);
    $organization = Organization::create(['slug' => 'monthly', 'name' => 'Monthly college', 'type' => 'college']);
    $campaign = Campaign::create(['organization_id' => $organization->id, 'title' => 'Monthly campaign', 'status' => 'published', 'currency' => 'TZS', 'fixed_amount_minor' => 2000]);
    $owner = User::create(['name' => 'Owner', 'email' => 'monthly@example.test', 'password' => 'fixture-password']);
    $url = "/api/campaigns/$campaign->id/schedules";
    $this->actingAs($owner)->postJson($url, ['kind' => 'installments', 'count' => 2, 'amount_minor' => 2000, 'key' => 'invalid'])->assertUnprocessable();
    $id = $this->postJson($url, ['kind' => 'monthly', 'count' => 2, 'amount_minor' => 2000, 'key' => 'monthly'])->assertCreated()->json('id');
    $item = DB::table('contribution_installments')->where('contribution_schedule_id', $id)->orderBy('sequence')->first();
    $pay = "/contribution-schedules/$id/installments/$item->id/pay";
    $this->postJson($pay, ['expected_total_minor' => 2000])->assertCreated()->assertJsonPath('status', 'pending');
    $this->postJson($pay, ['expected_total_minor' => 2000])->assertOk()->assertJsonPath('status', 'pending');
    $this->assertDatabaseCount('contributions', 1);
    $this->assertDatabaseCount('ledger_transactions', 0);
    $this->travel(11)->minutes();
    $this->artisan('unipass:sandbox-expire-contributions')->assertSuccessful();
    $this->postJson($pay, ['expected_total_minor' => 2000])->assertCreated()->assertJsonPath('status', 'pending');
    $this->assertDatabaseCount('contributions', 2);
});

it('refunds part of one scheduled contribution without reopening it or affecting other installments', function () {
    config(['unipass.payment_mode' => 'sandbox']);
    $organization = Organization::create(['slug' => 'installment-refunds', 'name' => 'Refund college', 'type' => 'college']);
    $campaign = Campaign::create(['organization_id' => $organization->id, 'title' => 'Installment refund fixture', 'status' => 'published', 'currency' => 'TZS']);
    $owner = User::create(['name' => 'Donor', 'email' => 'donor@example.test', 'password' => 'fixture-password']);
    $approver = User::create(['name' => 'Finance', 'email' => 'finance@example.test', 'password' => 'fixture-password']);
    foreach ([$owner, $approver] as $user) {
        DB::table('memberships')->insert(['organization_id' => $organization->id, 'user_id' => $user->id, 'status' => 'active']);
        PilotRoles::grant((int) $organization->id, (int) $user->id, 'finance-approver');
    }

    $schedule = $this->actingAs($owner)->postJson("/api/campaigns/$campaign->id/schedules", [
        'kind' => 'installments', 'count' => 2, 'amount_minor' => 2000, 'key' => 'schedule-refund',
    ])->assertCreated()->json('id');
    $item = DB::table('contribution_installments')->where('contribution_schedule_id', $schedule)->orderBy('sequence')->first();
    $pay = "/contribution-schedules/$schedule/installments/$item->id/pay";
    $this->postJson($pay, ['expected_total_minor' => 1000])->assertCreated();
    $payment = DB::table('payment_intents')->first();
    $request = "/api/payments/$payment->id/refund";
    $key = ['Idempotency-Key' => 'refund-scheduled-1'];
    $this->postJson($request, ['amount_minor' => 325])->assertUnprocessable();
    $refund = $this->postJson($request, ['amount_minor' => 325], $key)->assertCreated()->json('id');
    $this->postJson($request, ['amount_minor' => 325], $key)->assertCreated()->assertJsonPath('id', $refund);
    $decision = "/api/refunds/$refund/decision";
    $this->postJson($decision, ['decision' => 'approved'])->assertForbidden();
    $this->actingAs($approver)->postJson($decision, ['decision' => 'approved'])->assertOk()->assertJsonPath('status', 'completed');
    $this->postJson($decision, ['decision' => 'approved'])->assertOk();
    $this->assertDatabaseHas('contributions', ['id' => $payment->contribution_id, 'refunded_principal_minor' => 325, 'status' => 'confirmed']);
    $this->actingAs($owner)->withoutVite()->get('/contribution-schedules')->assertInertia(fn (AssertableInertia $p) => $p
        ->where('plans.data.0.installments.0.status', 'confirmed')
        ->where('plans.data.0.installments.0.refunded_principal_minor', 325)
        ->where('plans.data.0.installments.1.status', 'scheduled')
        ->where('plans.data.0.installments.1.refunded_principal_minor', 0));
    $this->get('/wallet')->assertInertia(fn (AssertableInertia $p) => $p->where('payments.0.refundable_minor', fn ($amount) => (int) $amount === 675)->where('payments.0.allows_partial', fn ($allowed) => (int) $allowed === 1));
    $this->postJson($request, ['amount_minor' => 676], ['Idempotency-Key' => 'too-much-installment'])->assertUnprocessable();
    $this->postJson($pay, ['expected_total_minor' => 1000])->assertOk()->assertJsonPath('status', 'confirmed');
    $this->assertDatabaseCount('contributions', 1);
    $this->assertDatabaseCount('contribution_installment_attempts', 1);
});

it('only starts expressly opted-in capped monthly sandbox installments on their due date', function () {
    config(['unipass.payment_mode' => 'sandbox', 'unipass.sandbox_recurring_contributions' => true]);
    $org = Organization::create(['slug' => 'sandbox-recurrence', 'name' => 'Sandbox recurrence', 'type' => 'college']);
    $campaign = Campaign::create(['organization_id' => $org->id, 'title' => 'Sandbox monthly', 'fee_type' => 'welfare', 'status' => 'published', 'currency' => 'TZS']);
    $owner = User::create(['name' => 'Recurring donor', 'email' => 'sandbox-monthly@example.test', 'password' => 'fixture-password']);
    $body = ['kind' => 'monthly', 'count' => 2, 'amount_minor' => 2000, 'key' => 'monthly-auto'];
    $url = "/api/campaigns/$campaign->id/schedules";
    $this->actingAs($owner)->postJson($url, [...$body, 'sandbox_auto_limit_minor' => 2000])->assertUnprocessable();
    $owner->markEmailAsVerified();
    $cancelled = $this->postJson($url, [...$body, 'key' => 'cancelled-monthly', 'sandbox_auto_limit_minor' => 2000])->assertCreated()->json('id');
    $this->deleteJson("/contribution-schedules/$cancelled")->assertNoContent();
    $this->postJson($url, [...$body, 'key' => 'manual-monthly'])->assertCreated();
    $automatic = $this->postJson($url, [...$body, 'sandbox_auto_limit_minor' => 2000])->assertCreated()->json('id');
    $this->postJson($url, [...$body, 'sandbox_auto_limit_minor' => 2100])->assertConflict();
    $this->artisan('unipass:sandbox-run-monthly-contributions')->expectsOutput('1 sandbox installments started; 0 skipped.')->assertSuccessful();
    $this->artisan('unipass:sandbox-run-monthly-contributions')->expectsOutput('0 sandbox installments started; 0 skipped.')->assertSuccessful();
    $this->assertDatabaseCount('contributions', 1);
    $installments = DB::table('contribution_installments')->where('contribution_schedule_id', $automatic)->orderBy('sequence')->get();
    $this->postJson("/contribution-schedules/$automatic/installments/{$installments[0]->id}/pay", ['expected_total_minor' => 2000])
        ->assertOk()->assertJsonPath('status', 'confirmed');
    $this->travelTo(CarbonImmutable::parse($installments[1]->due_on.' 10:00', 'Africa/Dar_es_Salaam'));
    $campaign->update(['fee_type' => 'general']);
    DB::table('fee_rules')->updateOrInsert(['organization_id' => $org->id, 'operation' => 'contribution'], [
        'basis_points' => 0, 'minimum_minor' => 50, 'payer' => 'buyer',
    ]);
    $this->artisan('unipass:sandbox-run-monthly-contributions')->expectsOutput('0 sandbox installments started; 1 skipped.')->assertSuccessful();
    $this->travel(1)->day();
    $this->artisan('unipass:sandbox-run-monthly-contributions')->expectsOutput('0 sandbox installments started; 0 skipped.')->assertSuccessful();
    $this->assertDatabaseCount('contributions', 1);
    config(['unipass.payment_mode' => 'disabled']);
    $this->postJson($url, [...$body, 'key' => 'disabled-auto', 'sandbox_auto_limit_minor' => 2500])->assertUnprocessable();
    $this->travelBack();
});

it('shows only tenant campaign aggregates and separates net receipts from voluntary unpaid installments', function () {
    config(['unipass.payment_mode' => 'sandbox']);
    $organization = Organization::create(['slug' => 'pledge-summary', 'name' => 'Summary college', 'type' => 'college']);
    $other = Organization::create(['slug' => 'pledge-other', 'name' => 'Other college', 'type' => 'college']);
    $owner = User::create(['name' => 'An anonymous donor', 'email' => 'summary-donor@example.test', 'password' => 'fixture-password']);
    $manager = User::create(['name' => 'Organizer', 'email' => 'summary-organizer@example.test', 'password' => 'fixture-password']);
    $this->withoutVite();
    foreach ([$owner, $manager] as $user) {
        DB::table('memberships')->insert(['organization_id' => $organization->id, 'user_id' => $user->id, 'status' => 'active']);
    }
    PilotRoles::grant($organization->id, $manager->id, 'organizer');
    $campaign = Campaign::create(['organization_id' => $organization->id, 'title' => 'Library drive', 'status' => 'published', 'currency' => 'TZS']);
    $foreign = Campaign::create(['organization_id' => $other->id, 'title' => 'The other drive', 'status' => 'published', 'currency' => 'TZS']);
    $this->actingAs($owner)->postJson("/api/campaigns/{$campaign->id}/contribute", ['amount_minor' => 250, 'anonymous' => true], ['Idempotency-Key' => 'summary-contribution'])->assertCreated();
    $this->postJson("/api/campaigns/{$foreign->id}/contribute", ['amount_minor' => 9000], ['Idempotency-Key' => 'summary-other'])->assertCreated();
    DB::table('contributions')->where('campaign_id', $campaign->id)->update(['refunded_principal_minor' => 40]);

    $scheduleUrl = "/api/campaigns/{$campaign->id}/schedules";
    $payload = ['kind' => 'installments', 'count' => 3, 'amount_minor' => 3000];
    $this->postJson($scheduleUrl, [...$payload, 'key' => 'summary-regular'])->assertCreated();
    $cancelled = $this->postJson($scheduleUrl, [...$payload, 'key' => 'summary-cancelled'])->assertCreated()->json('id');
    $pending = $this->postJson($scheduleUrl, [...$payload, 'key' => 'summary-processing'])->assertCreated()->json('id');
    $this->deleteJson("/contribution-schedules/$cancelled")->assertNoContent();
    $first = DB::table('contribution_installments')->where('contribution_schedule_id', $pending)->orderBy('sequence')->value('id');
    config(['unipass.sandbox_async_contributions' => true]);
    $this->postJson("/contribution-schedules/$pending/installments/$first/pay", ['expected_total_minor' => 1000])
        ->assertCreated()->assertJsonPath('status', 'pending');
    $this->deleteJson("/contribution-schedules/$pending")->assertNoContent();
    $this->travel(7)->days();
    $workspace = "/workspaces/{$organization->id}";
    $this->get($workspace)->assertInertia(fn (AssertableInertia $p) => $p->has('campaigns', 0));
    $this->actingAs($manager)->get("/workspaces/{$other->id}")->assertForbidden();
    $this->get($workspace)->assertInertia(fn (AssertableInertia $p) => $p->has('campaigns', 1)
        ->where('campaigns.0.id', $campaign->id)->where('campaigns.0.net_confirmed_minor', 210)
        ->where('campaigns.0.overdue_minor', 1000)->where('campaigns.0.today_minor', 1000)
        ->where('campaigns.0.upcoming_minor', 1000)->where('campaigns.0.processing_minor', 1000)
        ->missing('campaigns.0.user_id')->missing('campaigns.0.contributions')->missing('campaigns.0.installments'));
    $this->postJson("/api/campaigns/{$campaign->id}/close")->assertOk();
    $this->get($workspace)->assertInertia(fn (AssertableInertia $p) => $p
        ->where('campaigns.0.accepts_contributions', false)->where('campaigns.0.overdue_minor', 0)
        ->where('campaigns.0.processing_minor', 1000)->where('campaigns.0.net_confirmed_minor', 210));
});
