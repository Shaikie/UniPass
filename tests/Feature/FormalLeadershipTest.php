<?php

use App\Domain\Organizations\OrganizationAuthorization;
use App\Domain\Organizations\PilotRoles;
use App\Models\Organization;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;

uses(RefreshDatabase::class);

it('requires a verified successor, separate acceptance and independent approval without granting privileges', function () {
    config(['unipass.demo_seed' => true]);
    $this->seed(DatabaseSeeder::class);
    $tenant = (int) Organization::where('slug', 'coict')->value('id');
    $foreign = (int) Organization::where('slug', 'udsm')->value('id');
    $admin = User::where('email', 'administrator@unipass.test')->firstOrFail();
    $holder = User::where('email', 'organizer@unipass.test')->firstOrFail();
    $successor = User::where('email', 'demo@unipass.test')->firstOrFail();
    $unverified = User::create(['name' => 'Unverified', 'email' => 'noverify@example.test', 'password' => 'local-password']);
    DB::table('memberships')->insert(['organization_id' => $tenant, 'user_id' => $unverified->id, 'status' => 'active']);
    PilotRoles::grant($tenant, $holder->id, 'organization-admin');
    $term = DB::table('leadership_terms')->insertGetId([
        'organization_id' => $tenant, 'name' => 'Current', 'starts_at' => now()->subDays(3), 'expires_at' => now()->addDays(7),
    ]);
    $base = "/api/workspaces/$tenant/leadership";
    $position = $this->actingAs($admin)->postJson("$base/positions", ['term_id' => $term, 'holder_id' => $holder->id, 'name' => 'Events Chair'])
        ->assertCreated()->json('id');
    $data = ['position_id' => $position, 'successor_id' => $successor->id, 'transition_summary' => 'Event records and unfinished commitments reviewed.', 'checklist_complete' => true];
    $this->actingAs($holder)->postJson("$base/handovers", array_replace($data, ['successor_id' => $unverified->id]))->assertForbidden();
    $this->postJson("$base/handovers", array_replace($data, ['checklist_complete' => false]))->assertUnprocessable();
    $id = $this->postJson("$base/handovers", $data)->assertCreated()->json('id');
    $this->postJson("$base/handovers", $data)->assertConflict();
    $page = "/workspaces/$tenant/leadership";
    $this->withoutVite()->actingAs($unverified)->get($page)->assertInertia(fn (AssertableInertia $page) => $page
        ->component('Leadership')->has('handovers', 0)->has('members', 0));
    $this->actingAs($successor)->get($page)->assertInertia(fn (AssertableInertia $page) => $page
        ->component('Leadership')->where('handovers.0.id', $id)->where('handovers.0.status', 'pending'));
    $decision = "$base/handovers/$id";
    $this->actingAs($admin)->postJson($decision, ['action' => 'approve'])->assertConflict();
    $this->actingAs($successor)->postJson("/api/workspaces/$foreign/leadership/handovers/$id", ['action' => 'accept', 'acknowledged' => true])->assertNotFound();
    $this->postJson($decision, ['action' => 'accept'])->assertUnprocessable();
    $this->postJson($decision, ['action' => 'accept', 'acknowledged' => true])->assertOk()->assertJsonPath('status', 'accepted');
    $this->actingAs($holder)->postJson($decision, ['action' => 'approve'])->assertForbidden();
    $this->assertDatabaseHas('leadership_positions', ['id' => $position, 'holder_id' => $holder->id]);
    $this->actingAs($admin)->postJson($decision, ['action' => 'approve'])->assertOk()->assertJsonPath('status', 'finalized');
    $this->postJson($decision, ['action' => 'approve'])->assertOk()->assertJsonPath('status', 'finalized');
    $this->assertDatabaseHas('leadership_positions', ['id' => $position, 'holder_id' => $successor->id]);
    $this->assertDatabaseHas('audit_logs', ['organization_id' => $tenant, 'action' => 'leadership.handover_finalized', 'entity_id' => (string) $id]);
    expect(app(OrganizationAuthorization::class)->forOrganization($tenant, $successor->id, 'events.manage'))->toBeFalse();
});
