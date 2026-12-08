<?php
namespace App\Domain\Contributions;

use App\Domain\Audit\AuditRecorder;
use App\Models\Campaign;
use Illuminate\Support\Facades\DB;

final class ManageCampaigns
{
    public function __construct(private AuditRecorder $audit) {}

    public function create(int $organizationId, int $userId, array $data): Campaign
    {
        $this->assertMember($organizationId, $userId);
        $campaign = Campaign::create(array_merge($data, ['organization_id'=>$organizationId,'status'=>'draft']));
        $this->audit->record('campaign.created', Campaign::class, $campaign->id, null, $campaign->toArray());
        return $campaign;
    }

    public function publish(Campaign $campaign, int $userId): Campaign
    {
        $this->assertMember($campaign->organization_id, $userId);
        if ($campaign->status !== 'draft') throw new \RuntimeException('Only draft campaigns can be published.');
        if ($campaign->deadline && $campaign->deadline->isPast()) throw new \InvalidArgumentException('Campaign deadline must be in the future.');
        $campaign->update(['status'=>'published']);
        $this->audit->record('campaign.published', Campaign::class, $campaign->id, ['status'=>'draft'], ['status'=>'published']);
        return $campaign->fresh();
    }

    public function close(Campaign $campaign, int $userId): Campaign
    {
        $this->assertMember($campaign->organization_id, $userId);
        if (!in_array($campaign->status, ['published','active'], true)) throw new \RuntimeException('Only active campaigns can be closed.');
        $campaign->update(['status'=>'closed']);
        $this->audit->record('campaign.closed', Campaign::class, $campaign->id, ['status'=>$campaign->getOriginal('status')], ['status'=>'closed']);
        return $campaign->fresh();
    }

    private function assertMember(int $organizationId, int $userId): void
    {
        abort_unless(DB::table('memberships')->where('organization_id',$organizationId)->where('user_id',$userId)->where('status','active')->exists(), 403);
    }
}
