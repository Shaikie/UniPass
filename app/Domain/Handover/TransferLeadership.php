<?php

namespace App\Domain\Handover;

use App\Domain\Audit\AuditRecorder;
use App\Domain\Organizations\OrganizationAuthorization;
use App\Models\Handover;
use Illuminate\Support\Facades\DB;

final class TransferLeadership
{
    public function __construct(private AuditRecorder $audit) {}

    /** @param array<string, mixed> $payload */
    public function create(int $organizationId, int $fromUserId, int $toUserId, array $payload = []): Handover
    {
        abort_unless(app(OrganizationAuthorization::class)->forOrganization($organizationId, $fromUserId, 'handovers.manage'), 403);
        if ($fromUserId === $toUserId) {
            abort(422, __('Handover users must be different.'));
        }
        abort_unless(DB::table('memberships')->where('organization_id', $organizationId)->whereIn('user_id', [$fromUserId, $toUserId])->where('status', 'active')->count() === 2, 403);
        $handover = Handover::create(['organization_id' => $organizationId, 'from_user_id' => $fromUserId, 'to_user_id' => $toUserId, 'status' => 'pending', 'payload' => $payload]);
        $this->audit->record('handover.created', Handover::class, $handover->id, null, $handover->toArray(), (int) $handover->organization_id);

        return $handover;
    }

    public function accept(int $handoverId, int $userId): Handover
    {
        return DB::transaction(function () use ($handoverId, $userId) {
            $handover = Handover::query()->whereKey($handoverId)->lockForUpdate()->firstOrFail();
            abort_unless((int) $handover->to_user_id === $userId &&
                DB::table('memberships')->where(['organization_id' => $handover->organization_id, 'user_id' => $userId, 'status' => 'active'])->exists(), 403);
            if ($handover->status !== 'pending') {
                abort(409, __('This handover is no longer pending.'));
            }
            $handover->update(['status' => 'accepted', 'accepted_at' => now()]);
            $this->audit->record('handover.accepted', Handover::class, $handover->id, ['status' => 'pending'], ['status' => 'accepted'], (int) $handover->organization_id);

            return $handover->refresh();
        });
    }
}
