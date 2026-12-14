<?php

use App\Domain\Organizations\OrganizationAuthorization;
use App\Domain\Organizations\PilotRoles;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;

uses(RefreshDatabase::class);

function staffFixture(): array
{
    $makeUser = function (string $email): User {
        $user = User::create(['name' => $email, 'email' => $email, 'password' => 'local-test-only-password']);
        $user->markEmailAsVerified();

        return $user;
    };
    $home = Organization::create(['name' => 'Staff Home', 'slug' => 'staff-home', 'type' => 'college']);
    $away = Organization::create(['name' => 'Staff Away', 'slug' => 'staff-away', 'type' => 'college']);
    $admin = $makeUser('administrator@example.test');
    $member = $makeUser('member@example.test');
    $outsider = $makeUser('other@example.test');
    DB::table('memberships')->insert([
        ['organization_id' => $home->id, 'user_id' => $admin->id, 'status' => 'active'],
        ['organization_id' => $home->id, 'user_id' => $member->id, 'status' => 'active'],
        ['organization_id' => $away->id, 'user_id' => $outsider->id, 'status' => 'active'],
    ]);
    PilotRoles::grant($home->id, $admin->id, 'organization-admin');

    return [$home, $away, $admin, $member, $outsider];
}

it('enforces tenant boundaries and prevents self-grants or escalation through staff tools', function () {
    [$home, $away, $admin, $member, $outsider] = staffFixture();
    $base = "/workspaces/{$home->id}/staff";
    $term = ['name' => 'Incoming leadership', 'starts_at' => now()->addDay()->toISOString(), 'expires_at' => now()->addDays(10)->toISOString()];
    $this->actingAs($member)->getJson($base)->assertForbidden();
    $this->postJson("$base/terms", $term)->assertForbidden();
    $this->actingAs($admin)->postJson("/workspaces/{$away->id}/staff/terms", $term)->assertForbidden();
    $start = $this->postJson("$base/terms", $term)->assertCreated()->json('id');
    $other = DB::table('leadership_terms')->insertGetId([
        'organization_id' => $away->id, 'name' => 'Other term', 'starts_at' => now(), 'expires_at' => now()->addDays(5),
    ]);
    $this->postJson("$base/assignments", ['role' => 'organization-admin', 'email' => $member->email, 'term_id' => $start])->assertUnprocessable();
    $this->postJson("$base/assignments", ['role' => 'scanner', 'email' => $admin->email, 'term_id' => $start])->assertUnprocessable();
    $this->postJson("$base/assignments", ['role' => 'scanner', 'email' => $outsider->email, 'term_id' => $start])->assertUnprocessable();
    $this->postJson("$base/assignments", ['role' => 'scanner', 'email' => $member->email, 'term_id' => $other])->assertUnprocessable();
    $this->withoutVite()->get($base)->assertInertia(fn (AssertableInertia $page) => $page->component('Staff')->has('terms.data', 1)->has('assignments.data', 1));
});

it('activates a staff role only during its term and records idempotent grants and revocations', function () {
    [$home, , $admin, $member] = staffFixture();
    $base = "/workspaces/{$home->id}/staff";
    $this->actingAs($admin);
    $term = $this->postJson("$base/terms", ['name' => 'Two day appointment', 'starts_at' => now()->addDay()->toISOString(), 'expires_at' => now()->addDays(3)->toISOString()])->assertCreated()->json('id');
    $assign = ['role' => 'scanner', 'email' => $member->email, 'term_id' => $term];
    $id = $this->postJson("$base/assignments", $assign)->assertCreated()->json('id');
    $this->postJson("$base/assignments", $assign)->assertCreated()->assertJsonPath('id', $id);
    $canScan = fn () => app(OrganizationAuthorization::class)->forOrganization($home->id, $member->id, 'tickets.scan');
    expect($canScan())->toBeFalse();
    $this->travel(2)->days();
    expect($canScan())->toBeTrue();
    $this->travel(2)->days();
    expect($canScan())->toBeFalse();
    $this->travelBack();
    $this->travel(2)->days();
    $this->deleteJson("$base/assignments/$id")->assertNoContent();
    $this->deleteJson("$base/assignments/$id")->assertNoContent();
    expect($canScan())->toBeFalse();
    expect(DB::table('audit_logs')->where('entity_type', 'role_assignment')->where('entity_id', $id)->count())->toBe(2);
    $this->assertDatabaseHas('memberships', ['organization_id' => $home->id, 'user_id' => $member->id, 'status' => 'active']);
});
