<?php

namespace App\Domain\Handover;

use App\Domain\Audit\AuditRecorder;
use App\Domain\Organizations\OrganizationAuthorization;
use Illuminate\Support\Facades\DB;

final class FormalLeadership
{
    public function __construct(private OrganizationAuthorization $authorization, private AuditRecorder $audit) {}

    public function position(int $org, int $actor, int $term, int $holder, string $name): int
    {
        abort_unless($this->authorization->forOrganization($org, $actor, 'staff.manage'), 403);

        return DB::transaction(function () use ($org, $term, $holder, $name) {
            DB::table('organizations')->where(['id' => $org, 'status' => 'active'])->lockForUpdate()->firstOrFail();
            $this->term($org, $term);
            $this->member($org, $holder);
            abort_if(DB::table('leadership_positions')->where(['organization_id' => $org, 'leadership_term_id' => $term, 'name' => $name])->exists(), 409, __('This position already exists in the term.'));
            $id = DB::table('leadership_positions')->insertGetId([
                'organization_id' => $org, 'leadership_term_id' => $term, 'holder_id' => $holder, 'name' => $name,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit->record('leadership.position_created', 'leadership_position', $id, null, ['term_id' => $term, 'holder_id' => $holder], $org);

            return $id;
        }, 3);
    }

    public function submit(int $org, int $actor, int $position, int $successor, string $summary): int
    {
        abort_unless($this->authorization->forOrganization($org, $actor, 'handovers.manage'), 403);
        abort_if($actor === $successor, 422, __('Choose a different successor.'));

        return DB::transaction(function () use ($org, $actor, $position, $successor, $summary) {
            $role = $this->lockedPosition($org, $position);
            abort_unless((int) $role->holder_id === $actor, 403);
            $this->member($org, $actor);
            $this->member($org, $successor);
            abort_if(DB::table('formal_handovers')->where(['organization_id' => $org, 'leadership_position_id' => $position])
                ->whereIn('status', ['pending', 'accepted'])->exists(), 409, __('A handover for this position is already open.'));
            $id = DB::table('formal_handovers')->insertGetId([
                'organization_id' => $org, 'leadership_position_id' => $position, 'from_user_id' => $actor, 'to_user_id' => $successor,
                'transition_summary' => $summary, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit->record('leadership.handover_submitted', 'formal_handover', $id, null, ['position_id' => $position, 'successor_id' => $successor], $org);

            return $id;
        }, 3);
    }

    public function decide(int $org, int $actor, int $id, string $action): string
    {
        abort_unless(DB::table('organizations')->where(['id' => $org, 'status' => 'active'])->exists(), 403);
        $record = DB::table('formal_handovers')->where(['organization_id' => $org, 'id' => $id])->firstOrFail();
        $review = in_array($action, ['approve', 'reject'], true);
        abort_unless($review
            ? $this->authorization->forOrganization($org, $actor, 'staff.manage') && ! in_array($actor, [(int) $record->from_user_id, (int) $record->to_user_id], true)
            : ($action === 'withdraw' ? (int) $record->from_user_id === $actor : (int) $record->to_user_id === $actor), 403);

        return DB::transaction(function () use ($org, $actor, $record, $action) {
            $position = $this->lockedPosition($org, (int) $record->leadership_position_id, in_array($action, ['accept', 'approve'], true));
            $handover = DB::table('formal_handovers')->where(['organization_id' => $org, 'id' => $record->id])->lockForUpdate()->firstOrFail();
            $next = match ($action) {
                'accept' => 'accepted', 'decline' => 'declined', 'withdraw' => 'withdrawn', 'approve' => 'finalized', 'reject' => 'rejected',
                default => abort(422, __('Unknown handover action.')),
            };
            if ($handover->status === $next) {
                return $next;
            }
            $expected = match ($action) {
                'approve', 'reject' => ['accepted'],
                'withdraw' => ['pending', 'accepted'],
                default => ['pending'],
            };
            abort_unless(in_array($handover->status, $expected, true), 409, __('This handover cannot be changed now.'));
            if (in_array($action, ['accept', 'approve'], true)) {
                abort_unless((int) $position->holder_id === (int) $handover->from_user_id, 409, __('The position holder changed.'));
                $this->member($org, (int) $handover->from_user_id);
                $this->member($org, (int) $handover->to_user_id);
            }
            $data = ['status' => $next, 'updated_at' => now()];
            if ($action === 'accept') {
                $data['accepted_at'] = now();
            } elseif (in_array($action, ['approve', 'reject'], true)) {
                $data += ['decided_by' => $actor, 'decided_at' => now()];
            }
            if ($action === 'approve') {
                DB::table('leadership_positions')->where(['organization_id' => $org, 'id' => $position->id])
                    ->update(['holder_id' => $handover->to_user_id, 'updated_at' => now()]);
            }
            DB::table('formal_handovers')->where(['organization_id' => $org, 'id' => $handover->id])->update($data);
            $this->audit->record('leadership.handover_'.$next, 'formal_handover', $handover->id, ['status' => $handover->status], ['status' => $next], $org);

            return $next;
        }, 3);
    }

    private function lockedPosition(int $org, int $id, bool $current = true): \stdClass
    {
        $position = DB::table('leadership_positions')->where(['organization_id' => $org, 'id' => $id])->lockForUpdate()->firstOrFail();
        if ($current) {
            $this->term($org, (int) $position->leadership_term_id);
        }

        return $position;
    }

    private function term(int $org, int $id): void
    {
        abort_unless(DB::table('leadership_terms')->where(['organization_id' => $org, 'id' => $id])
            ->where('starts_at', '<=', now())->where('expires_at', '>', now())->lockForUpdate()->first() !== null, 409, __('Select a current term for this organization.'));
    }

    private function member(int $org, int $id): void
    {
        abort_unless(DB::table('memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')->where(['m.organization_id' => $org, 'm.user_id' => $id, 'm.status' => 'active'])
            ->whereNotNull('u.email_verified_at')->lockForUpdate()->first() !== null, 403, __('Choose an active, verified member of this organization.'));
    }
}
