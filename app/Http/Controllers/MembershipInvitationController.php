<?php

namespace App\Http\Controllers;

use App\Domain\Audit\AuditRecorder;
use App\Domain\Organizations\OrganizationAuthorization;
use App\Models\Organization;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

final class MembershipInvitationController extends Controller
{
    public function __construct(private OrganizationAuthorization $authorization, private AuditRecorder $audit) {}

    private function staff(Request $request, Organization $organization): void
    {
        abort_unless($request->user()->hasVerifiedEmail() &&
            $this->authorization->forOrganization((int) $organization->id, (int) $request->user()->id, 'staff.manage'), 403);
    }

    private function mutate(Request $request, Organization $organization, Closure $action): mixed
    {
        $this->staff($request, $organization);

        return DB::transaction(function () use ($request, $organization, $action) {
            $current = Organization::query()->lockForUpdate()->findOrFail($organization->id);
            $this->staff($request, $current);

            return $action((int) $current->id);
        }, 3);
    }

    public function create(Request $request, Organization $organization)
    {
        $data = $request->validate(['email' => 'required|email|max:255']);

        return $this->mutate($request, $organization, function (int $org) use ($request, $data) {
            $email = mb_strtolower(trim($data['email']));
            abort_if(DB::table('memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')
                ->where('m.organization_id', $org)->where('u.email', $email)->whereIn('m.status', ['active', 'suspended'])->exists(),
                409, 'This person already has a membership in the organization.');
            $prior = DB::table('membership_invitations')->where(['organization_id' => $org, 'email' => $email])
                ->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '>', now())->pluck('id');
            if ($prior->isNotEmpty()) {
                DB::table('membership_invitations')->where('organization_id', $org)->whereIn('id', $prior)
                    ->update(['revoked_at' => now(), 'updated_at' => now()]);
                foreach ($prior as $revoked) {
                    $this->audit->record('membership.invitation.revoked', 'membership_invitation', $revoked, null, ['reason' => 'replaced'], $org);
                }
            }
            $code = bin2hex(random_bytes(32));
            $id = DB::table('membership_invitations')->insertGetId([
                'organization_id' => $org, 'created_by' => $request->user()->id, 'email' => $email,
                'token_hash' => hash('sha256', $code), 'expires_at' => now()->addDays(7), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit->record('membership.invitation.created', 'membership_invitation', $id, null, null, $org);

            return response()->json(['id' => $id, 'url' => route('membership-invitation.show', ['token' => $code])], 201)
                ->header('Cache-Control', 'no-store');
        });
    }

    public function revoke(Request $request, Organization $organization, int $invitation)
    {
        return $this->mutate($request, $organization, function (int $org) use ($invitation) {
            $row = DB::table('membership_invitations')->where(['id' => $invitation, 'organization_id' => $org])->first();
            abort_unless($row && $row->accepted_at === null, 404);
            if ($row->revoked_at === null) {
                DB::table('membership_invitations')->where(['id' => $invitation, 'organization_id' => $org])
                    ->update(['revoked_at' => now(), 'updated_at' => now()]);
                $this->audit->record('membership.invitation.revoked', 'membership_invitation', $invitation, null, null, $org);
            }

            return response()->noContent();
        });
    }

    private function invitation(Request $request, string $token): object
    {
        abort_unless($request->user()->hasVerifiedEmail(), 403, 'Verify your email before accepting an invitation.');
        $row = DB::table('membership_invitations')->where('token_hash', hash('sha256', $token))->first();
        abort_unless($row && hash_equals($row->email, mb_strtolower($request->user()->email)), 404);

        return $row;
    }

    public function show(Request $request, string $token)
    {
        $row = $this->invitation($request, $token);
        $organization = Organization::query()->where('status', 'active')->findOrFail($row->organization_id);
        abort_if($row->revoked_at || $row->accepted_at || now()->gte($row->expires_at), 410, 'This invitation is no longer available.');

        return Inertia::render('AcceptInvitation', [
            'user' => $request->user()->only('name'),
            'organization' => $organization->only('name'),
            'acceptUrl' => route('membership-invitation.accept', ['token' => $token], false),
        ])->toResponse($request)->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function accept(Request $request, string $token)
    {
        $candidate = $this->invitation($request, $token);

        return DB::transaction(function () use ($request, $candidate) {
            $organization = Organization::query()->where('status', 'active')->lockForUpdate()->findOrFail($candidate->organization_id);
            $row = DB::table('membership_invitations')->where(['id' => $candidate->id, 'organization_id' => $organization->id])->lockForUpdate()->first();
            abort_if($row->revoked_at || $row->accepted_at || now()->gte($row->expires_at), 410, 'This invitation is no longer available.');
            $identity = ['organization_id' => $organization->id, 'user_id' => $request->user()->id];
            $membership = DB::table('memberships')->where($identity)->lockForUpdate()->first();
            abort_if($membership && ! in_array($membership->status, ['active', 'pending'], true), 409, 'Contact the organization about your membership.');
            if (! $membership) {
                DB::table('memberships')->insert([...$identity, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
            } elseif ($membership->status !== 'active') {
                DB::table('memberships')->where($identity)->update(['status' => 'active', 'updated_at' => now()]);
            }
            DB::table('membership_invitations')->where(['id' => $row->id, 'organization_id' => $organization->id])
                ->update(['accepted_at' => now(), 'accepted_by' => $request->user()->id, 'updated_at' => now()]);
            $this->audit->record('membership.invitation.accepted', 'membership_invitation', $row->id, null, null, (int) $organization->id);

            return response()->json(['workspace' => '/workspaces/'.$organization->id]);
        }, 3);
    }
}
