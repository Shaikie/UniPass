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

it('accepts only a valid verified tenant invitation once without granting staff rights', function () {
    [$home, $away, $admin, $member, $outsider] = staffFixture();
    $url = "/workspaces/$home->id/staff/invitations";
    $params = ['email' => $outsider->email];
    $this->actingAs($member)->postJson($url, $params)->assertForbidden();
    $this->actingAs($admin)->postJson("/workspaces/$away->id/staff/invitations", $params)->assertForbidden();
    $first = $this->postJson($url, $params)->assertCreated()->json();
    $second = $this->postJson($url, $params)->assertCreated()->json();
    $path = fn (array $invite) => parse_url($invite['url'], PHP_URL_PATH);
    $this->actingAs($member)->postJson($path($second))->assertNotFound();
    $this->actingAs($outsider)->postJson($path($first))->assertGone();
    $this->withoutVite()->get($path($second))->assertInertia(fn (AssertableInertia $p) => $p->component('AcceptInvitation'));
    $this->assertDatabaseMissing('memberships', ['organization_id' => $home->id, 'user_id' => $outsider->id]);
    $this->postJson($path($second))->assertOk()->assertJsonPath('workspace', "/workspaces/$home->id");
    $this->postJson($path($second))->assertGone();
    $this->assertDatabaseHas('memberships', ['organization_id' => $home->id, 'user_id' => $outsider->id, 'status' => 'active']);
    $this->assertDatabaseHas('memberships', ['organization_id' => $away->id, 'user_id' => $outsider->id, 'status' => 'active']);
    expect(app(OrganizationAuthorization::class)->forOrganization($home->id, $outsider->id, 'staff.manage'))->toBeFalse();
    expect(DB::table('membership_invitations')->where('id', $second['id'])->value('token_hash'))
        ->toBe(hash('sha256', basename($path($second))));
});

it('rejects unverified, revoked, and expired membership invitations', function () {
    [$home, , $admin] = staffFixture();
    $url = "/workspaces/$home->id/staff/invitations";
    $guest = User::create(['name' => 'Invitee', 'email' => 'invited@example.test', 'password' => 'local-test-only-password']);
    $params = ['email' => $guest->email];
    $first = $this->actingAs($admin)->postJson($url, $params)->assertCreated()->json();
    $this->actingAs($guest)->postJson(parse_url($first['url'], PHP_URL_PATH))->assertForbidden();
    $guest->markEmailAsVerified();
    $this->actingAs($admin)->deleteJson("$url/{$first['id']}")->assertNoContent();
    $this->actingAs($guest)->postJson(parse_url($first['url'], PHP_URL_PATH))->assertGone();
    $second = $this->actingAs($admin)->postJson($url, $params)->assertCreated()->json();
    $this->travel(8)->days();
    $this->actingAs($guest)->postJson(parse_url($second['url'], PHP_URL_PATH))->assertGone();
    $this->assertDatabaseMissing('memberships', ['organization_id' => $home->id, 'user_id' => $guest->id]);
});

it('suspends tenant membership and separately revokes staff access without automatically restoring it', function () {
    [$home, $away, $admin, $member] = staffFixture();
    $base = "/workspaces/$home->id/staff/memberships";
    DB::table('memberships')->insert(['organization_id' => $away->id, 'user_id' => $member->id, 'status' => 'active']);
    PilotRoles::grant($home->id, $member->id, 'scanner');
    $canScan = fn () => app(OrganizationAuthorization::class)->forOrganization($home->id, $member->id, 'tickets.scan');
    expect($canScan())->toBeTrue();
    $this->actingAs($admin)->patchJson($base, ['status' => 'suspended', 'email' => $admin->email])->assertForbidden();
    $this->patchJson($base, ['status' => 'suspended', 'email' => $member->email])->assertNoContent();
    $this->patchJson($base, ['status' => 'suspended', 'email' => $member->email])->assertNoContent();
    expect($canScan())->toBeFalse();
    $this->assertDatabaseHas('memberships', ['organization_id' => $home->id, 'user_id' => $member->id, 'status' => 'suspended']);
    $this->assertDatabaseHas('memberships', ['organization_id' => $away->id, 'user_id' => $member->id, 'status' => 'active']);
    $this->patchJson($base, ['status' => 'active', 'email' => $member->email])->assertNoContent();
    $this->assertDatabaseHas('memberships', ['organization_id' => $home->id, 'user_id' => $member->id, 'status' => 'active']);
    expect($canScan())->toBeFalse();
    expect(DB::table('audit_logs')->where('organization_id', $home->id)->where('action', 'membership.status_changed')->count())->toBe(2);
});
