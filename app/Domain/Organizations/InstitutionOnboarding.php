<?php

namespace App\Domain\Organizations;

use App\Domain\Audit\AuditRecorder;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class InstitutionOnboarding
{
    public function __construct(private ManageInstitutions $institutions, private AuditRecorder $audit) {}

    public function apply(User $user, string $name, string $slug): int
    {
        abort_unless($user->hasVerifiedEmail(), 403);
        Validator::make(compact('slug', 'name'), [
            'slug' => 'required|string|max:80|regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/',
            'name' => 'required|string|max:120',
        ])->validate();

        return DB::transaction(function () use ($user, $name, $slug) {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $previous = DB::table('institution_applications')->where('slug', $slug)->first();
            if ($previous && (int) $previous->user_id === (int) $user->id && $previous->name === $name) {
                return (int) $previous->id;
            }
            if ($previous || Organization::where('slug', $slug)->exists()) {
                throw ValidationException::withMessages(['slug' => 'Choose an unused institution identifier.']);
            }
            $now = now();
            DB::table('institution_applications')->insertOrIgnore([
                'user_id' => $user->id, 'name' => $name, 'slug' => $slug, 'status' => 'pending', 'created_at' => $now, 'updated_at' => $now,
            ]);
            $row = DB::table('institution_applications')->where('slug', $slug)->lockForUpdate()->first();
            if (! $row || (int) $row->user_id !== (int) $user->id) {
                throw ValidationException::withMessages(['slug' => 'Choose an unused institution identifier.']);
            }

            return (int) $row->id;
        }, 3);
    }

    /** Only exposed through the authenticated operator shell, not an HTTP route. */
    public function decide(int $id, bool $approve, string $operator): ?int
    {
        return DB::transaction(function () use ($id, $approve, $operator) {
            $application = DB::table('institution_applications')->where('id', $id)->lockForUpdate()->first();
            if (! $application) {
                throw ValidationException::withMessages(['application' => 'Unknown application.']);
            }
            $status = $approve ? 'approved' : 'rejected';
            if ($application->status === $status) {
                return $application->organization_id;
            }
            if ($application->status !== 'pending') {
                throw ValidationException::withMessages(['application' => 'Application already decided.']);
            }
            $org = null;
            if ($approve) {
                $applicant = User::query()->whereKey($application->user_id)->lockForUpdate()->firstOrFail();
                if (! $applicant->hasVerifiedEmail()) {
                    throw ValidationException::withMessages(['application' => 'Applicant must have verified email.']);
                }
                $org = $this->institutions->create($application->slug, $application->name, 'university', null);
                DB::table('memberships')->insert(['organization_id' => $org->id, 'user_id' => $applicant->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
                PilotRoles::grant((int) $org->id, (int) $applicant->id, 'organization-admin');
            }
            DB::table('institution_applications')->where('id', $id)->update([
                'organization_id' => $org?->id, 'status' => $status, 'decided_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit->record('institution.onboarding.'.$status, 'institution_application', $id, ['status' => 'pending'],
                ['status' => $status, 'operator_label' => $operator], $org?->id);

            return $org?->id;
        }, 3);
    }
}
