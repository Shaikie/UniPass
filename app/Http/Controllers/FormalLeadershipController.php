<?php

namespace App\Http\Controllers;

use App\Domain\Handover\FormalLeadership;
use App\Domain\Organizations\OrganizationAuthorization;
use App\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

final class FormalLeadershipController extends Controller
{
    public function show(Request $request, Organization $organization, OrganizationAuthorization $authorization): InertiaResponse
    {
        $org = (int) $organization->id;
        $user = $this->authenticatedUser($request);
        abort_unless($organization->status === 'active' && DB::table('memberships')->where(['organization_id' => $org, 'user_id' => $user->id, 'status' => 'active'])->exists(), 403);
        $admin = $authorization->forOrganization($org, $user->id, 'staff.manage');
        $manage = $authorization->forOrganization($org, $user->id, 'handovers.manage');
        $positions = DB::table('leadership_positions as p')->join('leadership_terms as t', function ($q) {
            $q->on('t.id', '=', 'p.leadership_term_id')->on('t.organization_id', '=', 'p.organization_id');
        })->where('p.organization_id', $org)->where('t.starts_at', '<=', now())->where('t.expires_at', '>', now());
        $handovers = DB::table('formal_handovers as h')->where('h.organization_id', $org)
            ->join('leadership_positions as p', fn ($q) => $q->on('p.id', '=', 'h.leadership_position_id')->on('p.organization_id', '=', 'h.organization_id'))
            ->where(fn ($q) => $q->where('h.from_user_id', $user->id)->orWhere('h.to_user_id', $user->id)->when($admin, fn ($q) => $q->orWhereIn('h.status', ['accepted', 'finalized', 'rejected'])))
            ->orderByDesc('h.id')->limit(50)->get(['h.id', 'h.from_user_id', 'h.to_user_id', 'h.status', 'h.transition_summary', 'p.name as position']);

        return Inertia::render('Leadership', [
            'user' => $user->only(['id', 'name']), 'organization' => $organization->only(['id', 'name']), 'admin' => $admin, 'manage' => $manage,
            'positions' => $positions->where('p.holder_id', $user->id)->orderBy('p.name')->limit(50)->get(['p.id', 'p.name']),
            'terms' => $admin ? DB::table('leadership_terms')->where('organization_id', $org)->where('starts_at', '<=', now())->where('expires_at', '>', now())->orderBy('name')->limit(50)->get(['id', 'name']) : [],
            'members' => ($admin || $manage) ? DB::table('memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')
                ->where(['m.organization_id' => $org, 'm.status' => 'active'])->whereNotNull('u.email_verified_at')->orderBy('u.name')->limit(250)->get(['u.id', 'u.name']) : [],
            'handovers' => $handovers,
        ]);
    }

    public function position(Request $request, Organization $organization, FormalLeadership $action): JsonResponse
    {
        $data = $request->validate(['term_id' => 'required|integer|min:1', 'holder_id' => 'required|integer|min:1', 'name' => 'required|string|max:120']);

        return response()->json(['id' => $action->position($organization->id, $this->authenticatedUser($request)->id, $data['term_id'], $data['holder_id'], $data['name'])], 201);
    }

    public function submit(Request $request, Organization $organization, FormalLeadership $action): JsonResponse
    {
        $data = $request->validate(['position_id' => 'required|integer|min:1', 'successor_id' => 'required|integer|min:1',
            'transition_summary' => 'required|string|min:10|max:2000', 'checklist_complete' => 'accepted']);

        return response()->json(['id' => $action->submit($organization->id, $this->authenticatedUser($request)->id, $data['position_id'], $data['successor_id'], $data['transition_summary'])], 201);
    }

    public function decide(Request $request, Organization $organization, int $handover, FormalLeadership $action): JsonResponse
    {
        $data = $request->validate([
            'action' => 'required|in:accept,decline,withdraw,approve,reject',
            'acknowledged' => 'exclude_unless:action,accept|required|accepted',
        ]);

        return response()->json(['status' => $action->decide($organization->id, $this->authenticatedUser($request)->id, $handover, $data['action'])]);
    }
}
