<?php

namespace App\Domain\Contributions;

use App\Domain\Audit\AuditRecorder;
use App\Domain\Organizations\OrganizationAuthorization;
use App\Models\Campaign;
use Illuminate\Support\Facades\DB;

final class ManageCampaigns
{
    public function __construct(private AuditRecorder $audit) {}

    /** @param array<string, mixed> $data */
    public function create(int $organizationId, int $userId, array $data): Campaign
    {
        $this->assertMember($organizationId, $userId);

        return DB::transaction(function () use ($organizationId, $data): Campaign {
            $campaign = Campaign::create(array_merge($data, ['organization_id' => $organizationId, 'status' => 'draft']));
            $this->audit->record('campaign.created', Campaign::class, $campaign->id, null, $campaign->toArray(), $organizationId);

            return $campaign;
        }, 3);
    }

    /** @param array<string, mixed> $data */
    public function update(Campaign $campaign, int $userId, array $data): Campaign
    {
        return $this->change($campaign, $userId, 'updated', function (Campaign $locked) use ($data): void {
            abort_unless($locked->status === 'draft', 409, __('Only draft campaigns can be edited.'));
            $locked->fill($data);
        });
    }

    public function publish(Campaign $campaign, int $userId): Campaign
    {
        return $this->change($campaign, $userId, 'published', function (Campaign $locked): void {
            abort_unless($locked->status === 'draft', 409, __('Only draft campaigns can be published.'));
            abort_if($locked->deadline && $locked->deadline->lte(now()), 422, __('Campaign deadline must be in the future.'));
            $locked->status = 'published';
        });
    }

    public function close(Campaign $campaign, int $userId): Campaign
    {
        return $this->change($campaign, $userId, 'closed', function (Campaign $locked): void {
            abort_unless(in_array($locked->status, ['published', 'active'], true), 409, __('Only active campaigns can be closed.'));
            $locked->status = 'closed';
        });
    }

    /** @param callable(Campaign): void $apply */
    private function change(Campaign $campaign, int $userId, string $action, callable $apply): Campaign
    {
        $this->assertMember($campaign->organization_id, $userId);

        return DB::transaction(function () use ($campaign, $userId, $action, $apply): Campaign {
            $locked = Campaign::query()->lockForUpdate()->findOrFail($campaign->id);
            $this->assertMember($locked->organization_id, $userId);
            $before = $locked->toArray();
            $apply($locked);
            if ($locked->isDirty()) {
                $locked->save();
                $this->audit->record('campaign.'.$action, Campaign::class, $locked->id, $before, $locked->toArray(), $locked->organization_id);
            }

            return $locked;
        }, 3);
    }

    private function assertMember(int $organizationId, int $userId): void
    {
        abort_unless(app(OrganizationAuthorization::class)->forOrganization($organizationId, $userId, 'campaigns.manage'), 403);
    }
}
