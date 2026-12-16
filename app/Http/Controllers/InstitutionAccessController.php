<?php

namespace App\Http\Controllers;

use App\Domain\Organizations\Entitlements;
use App\Domain\Organizations\InstitutionOnboarding;
use App\Domain\Organizations\OrganizationAuthorization;
use App\Domain\Organizations\SandboxInstitutionBilling;
use App\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

final class InstitutionAccessController extends Controller
{
    public function onboarding(Request $request): InertiaResponse
    {
        return Inertia::render('InstitutionOnboarding', [
            'user' => $this->authenticatedUser($request)->only('name'), 'verified' => $this->authenticatedUser($request)->hasVerifiedEmail(),
            'applications' => DB::table('institution_applications')->where('user_id', $this->authenticatedUser($request)->id)
                ->orderByDesc('id')->limit(30)->get(['id', 'name', 'slug', 'status', 'organization_id']),
        ]);
    }

    public function apply(Request $request, InstitutionOnboarding $onboarding): JsonResponse
    {
        $data = $request->validate(['name' => 'required|string|max:120', 'slug' => 'required|string|max:80']);

        return response()->json(['id' => $onboarding->apply($this->authenticatedUser($request), $data['name'], $data['slug'])], 201);
    }

    public function billing(Request $request, Organization $organization, OrganizationAuthorization $authorization, SandboxInstitutionBilling $billing, Entitlements $entitlements): InertiaResponse
    {
        abort_unless($this->authenticatedUser($request)->hasVerifiedEmail() && in_array($organization->type, ['university', 'college'], true)
            && $authorization->forOrganization((int) $organization->id, (int) $this->authenticatedUser($request)->id, 'staff.manage'), 403);

        return Inertia::render('InstitutionBilling', [
            'user' => $this->authenticatedUser($request)->only('name'), 'organization' => $organization->only('id', 'name'),
            'enabled' => $billing->enabled(), 'prices' => SandboxInstitutionBilling::SAMPLE_PRICES,
            'currentPlan' => $entitlements->subscription((int) $organization->id)->code ?? 'core',
            'invoices' => DB::table('institution_plan_invoices')->where('organization_id', $organization->id)
                ->orderByDesc('id')->limit(30)->get(['id', 'plan_code', 'status', 'amount_minor', 'currency']),
        ]);
    }

    public function stage(Request $request, Organization $organization, SandboxInstitutionBilling $billing): JsonResponse
    {
        $data = $request->validate(['plan' => 'required|in:campus,institution']);

        return response()->json(['id' => $billing->stage($organization, $this->authenticatedUser($request), $data['plan'])], 201);
    }
}
