<?php

use App\Domain\Organizations\PilotRoles;
use App\Models\Organization;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('requires independent tenant approval and only shares event announcements with members', function () {
    config(['unipass.demo_seed' => true, 'unipass.payment_mode' => 'sandbox']);
    $this->seed(DatabaseSeeder::class);
    $student = User::where('email', 'demo@unipass.test')->firstOrFail();
    $organizer = User::where('email', 'organizer@unipass.test')->firstOrFail();
    $org = (int) Organization::where('slug', 'coict')->value('id');
    DB::table('feature_flags')->insert(['organization_id' => $org, 'key' => 'event_moderation_required', 'enabled' => true]);
    PilotRoles::grant($org, $organizer->id, 'organization-admin');
    $admin = User::where('email', 'administrator@unipass.test')->firstOrFail();
    $out = User::create(['name' => 'Outsider', 'email' => 'outside-events@example.test', 'password' => 'test-password-123']);
    $event = $this->actingAs($organizer)->postJson('/api/events', [
        'organization_id' => $org, 'title' => 'Moderated demo', 'slug' => 'moderated-demo',
        'starts_at' => now()->addDay(), 'ends_at' => now()->addDays(2),
    ])->assertCreated()->json('id');
    $this->assertDatabaseHas('events', ['id' => $event, 'organization_id' => $org, 'fee_type' => 'general', 'visibility' => 'public', 'currency' => 'TZS', 'capacity' => null]);
    $base = "/api/events/$event";
    $this->postJson("$base/publish")->assertOk()->assertJsonPath('status', 'pending_approval');
    $this->postJson("$base/moderation", ['decision' => 'approved'])->assertForbidden();
    $this->patchJson($base, ['title' => 'Not yet reviewed'])->assertConflict();
    $this->actingAs($out)->postJson("$base/moderation", ['decision' => 'approved'])->assertForbidden();
    $this->actingAs($admin)->postJson("$base/moderation", ['decision' => 'rejected', 'reason' => 'Correct the event details.'])->assertOk()->assertJsonPath('status', 'draft');
    $this->actingAs($organizer)->postJson("$base/publish")->assertOk()->assertJsonPath('status', 'pending_approval');
    $this->actingAs($admin)->postJson("$base/moderation", ['decision' => 'approved'])->assertOk()->assertJsonPath('status', 'published');
    $this->actingAs($student)->postJson("$base/announcements", ['title' => 'Not allowed', 'body' => 'Unauthorized'])->assertForbidden();
    $this->actingAs($organizer)->postJson("$base/announcements", ['title' => 'Venue change', 'body' => 'Use the north entrance.'])->assertCreated();
    $this->actingAs($out)->getJson("$base/announcements")->assertNotFound();
    $this->actingAs($student)->getJson("$base/announcements")->assertOk()->assertJsonPath('announcements.0.title', 'Venue change');
    $this->assertDatabaseHas('event_review_requests', ['organization_id' => $org, 'event_id' => $event, 'status' => 'approved', 'decided_by' => $admin->id]);
});
