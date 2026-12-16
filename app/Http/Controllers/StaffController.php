<?php

namespace App\Http\Controllers;

use App\Domain\Audit\AuditRecorder;
use App\Domain\Organizations\OrganizationAuthorization;
use App\Domain\Organizations\PilotRoles;
use App\Models\Organization;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response;

class StaffController extends Controller
{
    private const WEB_ROLES = ['organizer', 'student-reviewer', 'scanner', 'finance', 'finance-approver', 'market-moderator'];

    public function __construct(
        private readonly OrganizationAuthorization $auth,
        private readonly AuditRecorder $audit,
    ) {}

    private function authorizeStaff(Request $request, Organization $organization): void
    {
        $user = $this->authenticatedUser($request);
        abort_unless($user->hasVerifiedEmail() && $this->auth->forOrganization((int) $organization->id, $user->id, 'staff.manage'), 403);
    }

    /**
     * @template TResponse of Response
     *
     * @param  Closure(int): TResponse  $action
     * @return TResponse
     */
    private function change(Request $request, Organization $organization, Closure $action): Response
    {
        $this->authorizeStaff($request, $organization);

        return DB::transaction(function () use ($request, $organization, $action) {
            $current = Organization::query()->lockForUpdate()->findOrFail($organization->id);
            $this->authorizeStaff($request, $current);

            return $action((int) $current->id);
        }, 3);
    }

    public function show(Request $request, Organization $organization): InertiaResponse
    {
        $this->authorizeStaff($request, $organization);
        $org = $organization->id;
        $termPage = DB::table('leadership_terms')->where('organization_id', $org)
            ->orderByDesc('starts_at')->orderByDesc('id')->paginate(30, ['id', 'name', 'starts_at', 'expires_at'], 'terms');
        $staffPage = DB::table('role_assignments as a')->join('roles as r', 'r.id', '=', 'a.role_id')
            ->join('users as u', 'u.id', '=', 'a.user_id')
            ->where('a.organization_id', $org)->where('r.organization_id', $org)->where('r.guard_name', 'web')
            ->orderByDesc('a.id')->paginate(30, ['a.id', 'a.user_id', 'u.name', 'r.name as role', 'a.starts_at', 'a.expires_at', 'a.revoked_at'], 'staff');
        $termPage->withQueryString();
        $staffPage->withQueryString();

        return Inertia::render('Staff', [
            'user' => $this->authenticatedUser($request)->only(['id', 'name']),
            'organization' => $organization->only(['id', 'name']),
            'assignments' => $staffPage,
            'terms' => $termPage,
            'upcomingTerms' => DB::table('leadership_terms')->where('organization_id', $org)
                ->where('expires_at', '>', now())->orderBy('starts_at')->limit(50)->get(['id', 'name']),
            'roles' => self::WEB_ROLES,
            'invitations' => DB::table('membership_invitations')->where('organization_id', $org)
                ->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '>', now())
                ->latest('id')->limit(50)->get(['id', 'email', 'expires_at']),
        ]);
    }

    public function updateMembership(Request $request, Organization $organization): HttpResponse
    {
        $data = $request->validate(['email' => 'required|email|max:255', 'status' => 'required|in:active,suspended']);

        return $this->change($request, $organization, function (int $org) use ($request, $data) {
            $membership = DB::table('memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')
                ->where('m.organization_id', $org)->where('u.email', mb_strtolower(trim($data['email'])))
                ->whereIn('m.status', ['active', 'suspended'])->first(['m.id', 'm.user_id', 'm.status']);
            abort_if($membership === null, 404);
            abort_if((int) $membership->user_id === (int) $this->authenticatedUser($request)->id ||
                DB::table('role_assignments as a')->join('roles as r', 'r.id', '=', 'a.role_id')
                    ->where(['a.organization_id' => $org, 'a.user_id' => $membership->user_id, 'r.organization_id' => $org, 'r.name' => 'organization-admin'])
                    ->whereNull('a.revoked_at')->where(fn ($q) => $q->whereNull('a.expires_at')->orWhere('a.expires_at', '>', now()))->exists(),
                403, __('An administrator membership cannot be changed here.'));
            if ($membership->status === $data['status']) {
                return response()->noContent();
            }
            if ($data['status'] === 'suspended') {
                $assignments = DB::table('role_assignments')->where(['organization_id' => $org, 'user_id' => $membership->user_id])
                    ->whereNull('revoked_at')->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->pluck('id');
                if ($assignments->isNotEmpty()) {
                    DB::table('role_assignments')->where('organization_id', $org)->whereIn('id', $assignments)
                        ->update(['revoked_at' => now(), 'updated_at' => now()]);
                    foreach ($assignments as $assignment) {
                        $this->audit->record('staff.revoked', 'role_assignment', $assignment, null, ['reason' => 'membership_suspended'], $org);
                    }
                }
            }
            DB::table('memberships')->where(['organization_id' => $org, 'id' => $membership->id])
                ->update(['status' => $data['status'], 'updated_at' => now()]);
            $this->audit->record('membership.status_changed', 'membership', $membership->id,
                ['status' => $membership->status], ['status' => $data['status']], $org);

            return response()->noContent();
        });
    }

    public function createTerm(Request $request, Organization $organization): JsonResponse
    {
        return $this->change($request, $organization, function (int $org) use ($request) {
            $data = $request->validate([
                'name' => 'required|string|max:100',
                'starts_at' => 'required|date',
                'expires_at' => 'required|date|after:starts_at|after:now|before:2038-01-01',
            ]);
            $term = [
                'organization_id' => $org, 'name' => $data['name'],
                'starts_at' => CarbonImmutable::parse($data['starts_at'])->utc(),
                'expires_at' => CarbonImmutable::parse($data['expires_at'])->utc(),
                'created_at' => now(), 'updated_at' => now(),
            ];
            $id = DB::table('leadership_terms')->insertGetId($term);
            $this->audit->record('leadership.term.created', 'leadership_term', $id, null, $term, $org);

            return response()->json(['id' => $id], 201);
        });
    }

    public function assign(Request $request, Organization $organization): JsonResponse
    {
        return $this->change($request, $organization, function (int $org) use ($request) {
            $data = $request->validate([
                'email' => 'required|email|max:255',
                'role' => ['required', Rule::in(self::WEB_ROLES)],
                'term_id' => 'required|integer|min:1',
            ]);
            $user = DB::table('users as u')->join('memberships as m', 'm.user_id', '=', 'u.id')
                ->where('u.email', mb_strtolower($data['email']))->whereNotNull('u.email_verified_at')
                ->where('m.organization_id', $org)->where('m.status', 'active')
                ->where('u.id', '!=', $this->authenticatedUser($request)->id)->value('u.id');
            if (! $user) {
                throw ValidationException::withMessages(['email' => __('Enter the verified email of another active member in this organization.')]);
            }
            try {
                $id = PilotRoles::grant($org, (int) $user, $data['role'], (int) $data['term_id']);
            } catch (\InvalidArgumentException) {
                throw ValidationException::withMessages(['term_id' => __('Select a current or future term in this organization.')]);
            }

            return response()->json(['id' => $id], 201);
        });
    }

    public function revoke(Request $request, Organization $organization, int $assignment): HttpResponse
    {
        return $this->change($request, $organization, function (int $org) use ($assignment, $request) {
            $entry = DB::table('role_assignments as a')->join('roles as r', 'r.id', '=', 'a.role_id')
                ->where('a.organization_id', $org)->where('r.organization_id', $org)
                ->where('a.id', $assignment)->where('a.user_id', '!=', $this->authenticatedUser($request)->id)
                ->where('r.guard_name', 'web')->whereIn('r.name', self::WEB_ROLES)
                ->select('a.id', 'a.revoked_at')->first();
            abort_if($entry === null, 404);
            if ($entry->revoked_at === null) {
                DB::table('role_assignments')->where('organization_id', $org)->where('id', $assignment)
                    ->update(['revoked_at' => now(), 'updated_at' => now()]);
                $this->audit->record('staff.revoked', 'role_assignment', $assignment, null, null, $org);
            }

            return response()->noContent();
        });
    }
}
