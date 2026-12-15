<?php

namespace App\Http\Controllers;

use App\Domain\Organizations\Entitlements;
use App\Domain\Organizations\InstitutionOnboarding;
use App\Domain\Organizations\OrganizationAuthorization;
use App\Domain\Organizations\SandboxInstitutionBilling;
use App\Models\Organization;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

final class InstitutionAccessController extends Controller
{
    public function onboarding(Request $request)
    {
        return Inertia::render('InstitutionOnboarding', [
            'user' => $request->user()->only('name'), 'verified' => $request->user()->hasVerifiedEmail(),
            'applications' => DB::table('institution_applications')->where('user_id', $request->user()->id)
                ->orderByDesc('id')->limit(30)->get(['id', 'name', 'slug', 'status', 'organization_id']),
        ]);
    }

    public function apply(Request $request, InstitutionOnboarding $onboarding)
    {
        $data = $request->validate(['name' => 'required|string|max:120', 'slug' => 'required|string|max:80']);

        return response()->json(['id' => $onboarding->apply($request->user(), $data['name'], $data['slug'])], 201);
    }

    public function billing(Request $request, Organization $organization, OrganizationAuthorization $authorization, SandboxInstitutionBilling $billing, Entitlements $entitlements)
    {
        abort_unless($request->user()->hasVerifiedEmail() && in_array($organization->type, ['university', 'college'], true)
            && $authorization->forOrganization((int) $organization->id, (int) $request->user()->id, 'staff.manage'), 403);

        return Inertia::render('InstitutionBilling', [
            'user' => $request->user()->only('name'), 'organization' => $organization->only('id', 'name'),
            'enabled' => $billing->enabled(), 'prices' => SandboxInstitutionBilling::SAMPLE_PRICES,
            'currentPlan' => $entitlements->subscription((int) $organization->id)?->code ?? 'core',
            'invoices' => DB::table('institution_plan_invoices')->where('organization_id', $organization->id)
                ->orderByDesc('id')->limit(30)->get(['id', 'plan_code', 'status', 'amount_minor', 'currency']),
        ]);
    }

    public function stage(Request $request, Organization $organization, SandboxInstitutionBilling $billing)
    {
        $data = $request->validate(['plan' => 'required|in:campus,institution']);

        return response()->json(['id' => $billing->stage($organization, $request->user(), $data['plan'])], 201);
    }
}
