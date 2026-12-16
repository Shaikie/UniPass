<?php

namespace App\Domain\Contributions;

use App\Domain\Audit\AuditRecorder;
use App\Domain\Organizations\OrganizationAuthorization;
use App\Models\Campaign;

final class ManageCampaigns
{
    public function __construct(private AuditRecorder $audit) {}

    /** @param array<string, mixed> $data */
    public function create(int $organizationId, int $userId, array $data): Campaign
    {
        $this->assertMember($organizationId, $userId);
        $campaign = Campaign::create(array_merge($data, ['organization_id' => $organizationId, 'status' => 'draft']));
        $this->audit->record('campaign.created', Campaign::class, $campaign->id, null, $campaign->toArray(), (int) $campaign->organization_id);

        return $campaign;
    }

    public function publish(Campaign $campaign, int $userId): Campaign
    {
        $this->assertMember($campaign->organization_id, $userId);
        if ($campaign->status !== 'draft') {
            abort(409, __('Only draft campaigns can be published.'));
        }
        if ($campaign->deadline && $campaign->deadline->isPast()) {
            abort(422, __('Campaign deadline must be in the future.'));
        }
        $campaign->update(['status' => 'published']);
        $this->audit->record('campaign.published', Campaign::class, $campaign->id, ['status' => 'draft'], ['status' => 'published'], (int) $campaign->organization_id);

        return $campaign->refresh();
    }

    public function close(Campaign $campaign, int $userId): Campaign
    {
        $this->assertMember($campaign->organization_id, $userId);
        if (! in_array($campaign->status, ['published', 'active'], true)) {
            abort(409, __('Only active campaigns can be closed.'));
        }
        $before = $campaign->status;
        $campaign->update(['status' => 'closed']);
        $this->audit->record('campaign.closed', Campaign::class, $campaign->id, ['status' => $before], ['status' => 'closed'], (int) $campaign->organization_id);

        return $campaign->refresh();
    }

    private function assertMember(int $organizationId, int $userId): void
    {
        abort_unless(app(OrganizationAuthorization::class)->forOrganization($organizationId, $userId, 'campaigns.manage'), 403);
    }
}
