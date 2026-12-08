<?php
namespace App\Domain\Handover;

use App\Domain\Audit\AuditRecorder;
use App\Models\Handover;
use Illuminate\Support\Facades\DB;

final class TransferLeadership
{
    public function __construct(private AuditRecorder $audit) {}

    public function create(int $organizationId, int $fromUserId, int $toUserId, array $payload = []): Handover
    {
        if ($fromUserId === $toUserId) throw new \InvalidArgumentException('Handover users must be different.');
        abort_unless(DB::table('memberships')->where('organization_id',$organizationId)->whereIn('user_id',[$fromUserId,$toUserId])->where('status','active')->count() === 2, 403);
        $handover = Handover::create(['organization_id'=>$organizationId,'from_user_id'=>$fromUserId,'to_user_id'=>$toUserId,'status'=>'pending','payload'=>$payload]);
        $this->audit->record('handover.created', Handover::class, $handover->id, null, $handover->toArray());
        return $handover;
    }

    public function accept(int $handoverId, int $userId): Handover
    {
        return DB::transaction(function () use ($handoverId,$userId) {
            $handover = Handover::query()->whereKey($handoverId)->lockForUpdate()->firstOrFail();
            if ($handover->to_user_id !== $userId) throw new \RuntimeException('Only the designated successor can accept this handover.');
            if ($handover->status !== 'pending') throw new \RuntimeException('This handover is no longer pending.');
            $handover->update(['status'=>'accepted','accepted_at'=>now()]);
            $this->audit->record('handover.accepted', Handover::class, $handover->id, ['status'=>'pending'], ['status'=>'accepted']);
            return $handover->fresh();
        });
    }
}
