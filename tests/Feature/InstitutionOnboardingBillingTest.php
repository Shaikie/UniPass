<?php

use App\Domain\Organizations\Entitlements;
use App\Domain\Organizations\OrganizationAuthorization;
use App\Domain\Organizations\PilotRoles;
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
    $this->assertDatabaseCount('ledger_transactions', 0);
    $command = ['organization' => $org->slug, 'invoice' => $invoice, 'decision' => 'settle', '--operator' => 'test operator'];
    $this->artisan('unipass:institution-invoice-decide', [...$command, 'organization' => $unrelated->slug])->assertExitCode(1);
    $this->artisan('unipass:institution-invoice-decide', $command)->assertSuccessful();
    $this->artisan('unipass:institution-invoice-decide', $command)->assertSuccessful();
    $this->assertDatabaseHas('institution_plan_invoices', ['id' => $invoice, 'organization_id' => $org->id, 'status' => 'sandbox_settled', 'currency' => 'TZS']);
    expect(app(Entitlements::class)->subscription($org->id)->code)->toBe('campus')
        ->and(DB::table('subscriptions')->where('organization_id', $org->id)->count())->toBe(1);
    $this->assertDatabaseCount('ledger_transactions', 1);
    $row = DB::table('institution_plan_invoices')->find($invoice);
    $finance = User::create(['name' => 'Finance approver', 'email' => 'invoice-approver@example.test', 'password' => 'sandbox-fixture']);
    $finance->markEmailAsVerified();
    DB::table('memberships')->insert(['organization_id' => $org->id, 'user_id' => $finance->id, 'status' => 'active']);
    PilotRoles::grant($org->id, $admin->id, 'finance-approver');
    PilotRoles::grant($org->id, $finance->id, 'finance-approver');
    $day = now('Africa/Dar_es_Salaam')->toDateString();
    DB::table('institution_plan_invoices')->insert([
        'organization_id' => $org->id, 'requested_by' => $admin->id, 'plan_code' => 'campus', 'status' => 'sandbox_settled',
        'sandbox_reference' => 'historical-sandbox-no-ledger', 'settled_at' => $row->settled_at, 'amount_minor' => 1000, 'currency' => 'TZS',
    ]);
    $path = "/workspaces/$org->id/sandbox-settlements";
    $statement = "kind,reference,amount_minor,currency,provider_fee_minor\ncharge,$row->sandbox_reference,25000,TZS,0\n";
    $draft = ['scope' => 'institution', 'reference' => 'invoice-closed-1', 'from' => $day, 'to' => $day, 'statement' => $statement];
    $this->travel(1)->day();
    $this->postJson($path, [...$draft, 'statement' => $statement."charge,historical-sandbox-no-ledger,1000,TZS,0\n"])->assertUnprocessable();
    $this->postJson($path, [...$draft, 'scope' => 'checkout'])->assertUnprocessable();
    $batch = $this->postJson($path, $draft)->assertCreated()->assertJsonPath('amount_minor', 25000)->json('id');
    $this->postJson("$path/$batch/decision", ['decision' => 'approve'])->assertForbidden();
    $posted = $this->actingAs($finance)->postJson("$path/$batch/decision", ['decision' => 'approve'])->assertOk()
        ->assertJsonPath('status', 'posted')->json('ledger_transaction_id');
    $this->postJson("$path/$batch/decision", ['decision' => 'approve'])->assertOk()->assertJsonPath('ledger_transaction_id', $posted);
    $entries = DB::table('ledger_entries as e')->join('ledger_accounts as a', 'a.id', '=', 'e.ledger_account_id')
        ->where('e.ledger_transaction_id', $posted)->pluck('a.code', 'e.direction');
    expect($entries['credit'])->toBe('SANDBOX_INVOICE_CLEARING')->and($entries['debit'])->toBe('SBX_INVOICE_SETTLED_CASH');
    $this->assertDatabaseMissing('ledger_accounts', ['organization_id' => $org->id, 'code' => 'CASH_CLEARING']);
    $this->assertDatabaseCount('ledger_transactions', 2);
    $this->travelBack();
    $this->actingAs($admin);
    config(['unipass.payment_mode' => 'disabled']);
    $this->postJson($url, ['plan' => 'campus'])->assertServiceUnavailable();
});
