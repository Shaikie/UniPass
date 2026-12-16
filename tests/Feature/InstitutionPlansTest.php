<?php

use App\Domain\Organizations\Entitlements;
use App\Domain\Organizations\ManageInstitutions;
use App\Domain\Organizations\OrganizationAuthorization;
use App\Domain\Organizations\PilotRoles;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

it('creates a valid institution tree without propagating access and applies an audited plan', function () {
    $this->artisan('unipass:organization-create', ['slug' => 'new-university', 'name' => 'New university', 'type' => 'university'])->assertExitCode(0);
    $this->artisan('unipass:organization-create', ['slug' => 'bad-campus', 'name' => 'Bad Campus', 'type' => 'campus'])->assertExitCode(1);
    $this->artisan('unipass:organization-create', ['slug' => 'new-campus', 'name' => 'New campus', 'type' => 'campus', '--parent' => 'new-university'])->assertExitCode(0);
    $parent = Organization::where('slug', 'new-university')->firstOrFail();
    $child = Organization::where('slug', 'new-campus')->firstOrFail();
    $owner = User::create(['name' => 'Operator', 'email' => 'operator@example.test', 'password' => 'local-fixture-only']);
    $owner->markEmailAsVerified();
    $this->artisan('unipass:enroll', ['organization' => $parent->slug, 'email' => $owner->email, '--role' => 'organization-admin'])->assertExitCode(0);
    $auth = app(OrganizationAuthorization::class);
    expect($auth->forOrganization($parent->id, $owner->id, 'staff.manage'))->toBeTrue()
        ->and($auth->forOrganization($child->id, $owner->id, 'staff.manage'))->toBeFalse();

    expect(app(Entitlements::class)->features($child->id)['marketplace'])->toBeFalse();
    $this->artisan('unipass:plan-set', ['organization' => $child->slug, 'plan' => 'campus'])->assertExitCode(0);
    expect(app(Entitlements::class)->features($child->id)['marketplace'])->toBeTrue()
        ->and(app(Entitlements::class)->features($parent->id)['marketplace'])->toBeFalse();
    app(ManageInstitutions::class)->setPlan($child, 'core', null);
    expect(DB::table('subscriptions')->where('organization_id', $child->id)->where('status', 'active')->count())->toBe(1)
        ->and(app(Entitlements::class)->features($child->id)['marketplace'])->toBeFalse();
    $this->assertDatabaseHas('audit_logs', ['organization_id' => $child->id, 'action' => 'subscription.plan.changed']);
});

it('does not double count staff in multiple roles or block adjacent appointments', function () {
    $org = Organization::create(['slug' => 'seat-limits', 'name' => 'Seat limits', 'type' => 'college']);
    $create = function (string $email) use ($org): User {
        $u = User::create(['name' => 'Test staff', 'email' => $email, 'password' => 'local-fixture-only']);
        DB::table('memberships')->insert(['user_id' => $u->id, 'organization_id' => $org->id, 'status' => 'active']);

        return $u;
    };
    $first = $create('first-seat@example.test');
    $second = $create('next-seat@example.test');
    $plan = DB::table('plans')->insertGetId(['code' => 'small-team', 'name' => 'Small team', 'features' => '{"admin_seats":1}', 'active' => true]);
    DB::table('subscriptions')->insert(['plan_id' => $plan, 'organization_id' => $org->id, 'status' => 'active', 'starts_at' => now()]);
    $startTerm = DB::table('leadership_terms')->insertGetId(['name' => 'First term', 'organization_id' => $org->id, 'starts_at' => now()->addDay()->startOfDay(), 'expires_at' => now()->addDays(2)->startOfDay()]);
    $following = DB::table('leadership_terms')->insertGetId(['name' => 'Following term', 'organization_id' => $org->id, 'starts_at' => now()->addDays(2)->startOfDay(), 'expires_at' => now()->addDays(3)->startOfDay()]);
    PilotRoles::grant($org->id, $first->id, 'scanner', $startTerm);
    PilotRoles::grant($org->id, $first->id, 'organizer', $startTerm);
    expect(fn () => PilotRoles::grant($org->id, $second->id, 'organizer', $startTerm))->toThrow(ValidationException::class);
    expect(PilotRoles::grant($org->id, $second->id, 'organizer', $following))->toBeGreaterThan(0);
    $this->assertDatabaseCount('role_assignments', 3);
});
