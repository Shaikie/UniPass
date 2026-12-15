<?php

use App\Models\Campaign;
use App\Models\Organization;
use App\Models\User;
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
