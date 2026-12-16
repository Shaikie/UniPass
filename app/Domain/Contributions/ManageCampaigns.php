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
        $this->assertPermission($organizationId, $userId, 'campaigns.manage');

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

    public function submit(Campaign $campaign, int $userId): Campaign
    {
        return $this->change($campaign, $userId, 'submitted', function (Campaign $locked) use ($userId): void {
            abort_unless($locked->status === 'draft', 409, __('Only draft campaigns can be submitted.'));
            $this->assertFutureDeadline($locked);
            DB::table('campaign_reviews')->insert([
                'organization_id' => $locked->organization_id, 'campaign_id' => $locked->id,
                'submitted_by' => $userId, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $locked->status = 'pending_approval';
        });
    }

    public function decide(Campaign $campaign, int $reviewer, string $decision, ?string $reason): Campaign
    {
        return $this->change($campaign, $reviewer, 'review_'.$decision, function (Campaign $locked) use ($reviewer, $decision, $reason): void {
            abort_unless($locked->status === 'pending_approval', 409, __('This campaign is not awaiting approval.'));
            $scope = ['organization_id' => $locked->organization_id, 'campaign_id' => $locked->id, 'status' => 'pending'];
            $review = DB::table('campaign_reviews')->where($scope)->lockForUpdate()->first();
            abort_unless($review !== null, 409, __('This campaign is not awaiting approval.'));
            $editedByReviewer = DB::table('audit_logs')->where([
                'organization_id' => $locked->organization_id, 'entity_type' => Campaign::class,
                'entity_id' => (string) $locked->id, 'actor_id' => $reviewer,
            ])->whereIn('action', ['campaign.created', 'campaign.updated'])->exists();
            abort_if((int) $review->submitted_by === $reviewer || $editedByReviewer, 403, __('A different administrator must review the campaign.'));
            $approve = $decision === 'approved';
            if ($approve) {
                $this->assertFutureDeadline($locked);
            }
            DB::table('campaign_reviews')->where($scope)->where('id', $review->id)->update([
                'status' => $decision, 'decided_by' => $reviewer, 'reason' => $reason, 'updated_at' => now(),
            ]);
            $locked->status = $approve ? 'published' : 'draft';
        }, 'staff.manage');
    }

    private function assertFutureDeadline(Campaign $campaign): void
    {
        abort_if($campaign->deadline && $campaign->deadline->lte(now()), 422, __('Campaign deadline must be in the future.'));
    }

    public function close(Campaign $campaign, int $userId): Campaign
    {
        return $this->change($campaign, $userId, 'closed', function (Campaign $locked): void {
            abort_unless(in_array($locked->status, ['published', 'active'], true), 409, __('Only active campaigns can be closed.'));
            $locked->status = 'closed';
        });
    }

    /** @param callable(Campaign): void $apply */
    private function change(Campaign $campaign, int $userId, string $action, callable $apply, string $permission = 'campaigns.manage'): Campaign
    {
        $this->assertPermission($campaign->organization_id, $userId, $permission);

        return DB::transaction(function () use ($campaign, $userId, $action, $apply, $permission): Campaign {
            $locked = Campaign::query()->lockForUpdate()->findOrFail($campaign->id);
            $this->assertPermission($locked->organization_id, $userId, $permission);
            $before = $locked->toArray();
            $apply($locked);
            if ($locked->isDirty()) {
                $locked->save();
                $this->audit->record('campaign.'.$action, Campaign::class, $locked->id, $before, $locked->toArray(), $locked->organization_id);
            }

            return $locked;
        }, 3);
    }

    private function assertPermission(int $organizationId, int $userId, string $permission): void
    {
        abort_unless(app(OrganizationAuthorization::class)->forOrganization($organizationId, $userId, $permission), 403);
    }
}
