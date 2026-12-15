<?php

use App\Domain\Organizations\Entitlements;
use App\Domain\Organizations\OrganizationAuthorization;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;

uses(RefreshDatabase::class);

it('provisions independent universities only after platform operator approval and never inherits access', function () {
    $first = User::create(['name' => 'Applicant', 'email' => 'applicant@example.test', 'password' => 'sandbox-fixture']);
    $second = User::create(['name' => 'Other applicant', 'email' => 'other-applicant@example.test', 'password' => 'sandbox-fixture']);
    $input = ['name' => 'Sample University', 'slug' => 'sample-university'];
    $this->actingAs($first)->postJson('/institutions/onboarding', $input)->assertForbidden();
    $first->markEmailAsVerified();
    $second->markEmailAsVerified();
    $id = $this->actingAs($first)->postJson('/institutions/onboarding', $input)->assertCreated()->json('id');
    $this->postJson('/institutions/onboarding', $input)->assertCreated()->assertJsonPath('id', $id);
    $this->actingAs($second)->postJson('/institutions/onboarding', $input)->assertUnprocessable();
    $this->withoutVite()->get('/institutions/onboarding')->assertInertia(fn (AssertableInertia $p) => $p->component('InstitutionOnboarding')->has('applications', 0));
    $secondId = $this->postJson('/institutions/onboarding', ['name' => 'Other University', 'slug' => 'other-university'])->assertCreated()->json('id');
    $this->assertDatabaseCount('organizations', 0);
    $this->artisan('unipass:institution-application-decide', ['id' => $id, 'decision' => 'approve', '--operator' => 'test operator'])->assertSuccessful();
    $this->artisan('unipass:institution-application-decide', ['id' => $id, 'decision' => 'approve', '--operator' => 'test operator'])->assertSuccessful();
    $this->artisan('unipass:institution-application-decide', ['id' => $secondId, 'decision' => 'approve', '--operator' => 'test operator'])->assertSuccessful();
    $org = Organization::where('slug', 'sample-university')->firstOrFail();
    $other = Organization::where('slug', 'other-university')->firstOrFail();
    expect(app(OrganizationAuthorization::class)->forOrganization($org->id, $first->id, 'staff.manage'))->toBeTrue()
        ->and(app(OrganizationAuthorization::class)->forOrganization($other->id, $first->id, 'staff.manage'))->toBeFalse();
    $this->assertDatabaseCount('organizations', 2);
});

it('stages tenant invoices without payment and grants the sample plan once only after sandbox settlement', function () {
    config(['unipass.payment_mode' => 'sandbox']);
    $admin = User::create(['name' => 'Applicant', 'email' => 'invoice@example.test', 'password' => 'sandbox-fixture']);
    $admin->markEmailAsVerified();
    $app = $this->actingAs($admin)->postJson('/institutions/onboarding', ['name' => 'Invoice University', 'slug' => 'invoice-university'])->assertCreated()->json('id');
    $this->artisan('unipass:institution-application-decide', ['id' => $app, 'decision' => 'approve', '--operator' => 'test operator'])->assertSuccessful();
    $org = Organization::where('slug', 'invoice-university')->firstOrFail();
    $unrelated = Organization::create(['name' => 'Unrelated University', 'slug' => 'unrelated', 'type' => 'university']);
    $url = "/workspaces/$org->id/institution-billing";
    $this->postJson("/workspaces/$unrelated->id/institution-billing", ['plan' => 'campus'])->assertForbidden();
    $this->withoutVite()->get($url)->assertInertia(fn (AssertableInertia $p) => $p->component('InstitutionBilling')->where('enabled', true));
    $invoice = $this->postJson($url, ['plan' => 'campus'])->assertCreated()->json('id');
    $this->postJson($url, ['plan' => 'campus'])->assertCreated()->assertJsonPath('id', $invoice);
    $this->postJson($url, ['plan' => 'institution'])->assertConflict();
    expect(app(Entitlements::class)->subscription($org->id))->toBeNull();
    $command = ['organization' => $org->slug, 'invoice' => $invoice, 'decision' => 'settle', '--operator' => 'test operator'];
    $this->artisan('unipass:institution-invoice-decide', [...$command, 'organization' => $unrelated->slug])->assertExitCode(1);
    $this->artisan('unipass:institution-invoice-decide', $command)->assertSuccessful();
    $this->artisan('unipass:institution-invoice-decide', $command)->assertSuccessful();
    $this->assertDatabaseHas('institution_plan_invoices', ['id' => $invoice, 'organization_id' => $org->id, 'status' => 'sandbox_settled', 'currency' => 'TZS']);
    expect(app(Entitlements::class)->subscription($org->id)->code)->toBe('campus')
        ->and(DB::table('subscriptions')->where('organization_id', $org->id)->count())->toBe(1);
    $this->assertDatabaseCount('ledger_transactions', 0);
    config(['unipass.payment_mode' => 'disabled']);
    $this->postJson($url, ['plan' => 'campus'])->assertServiceUnavailable();
});
