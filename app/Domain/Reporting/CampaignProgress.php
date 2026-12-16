<?php

namespace App\Domain\Reporting;

use App\Models\Campaign;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class CampaignProgress
{
    /**
     * Only aggregates are exposed. A voluntary schedule is not a receivable.
     *
     * @return list<array<string, mixed>>
     */
    public function forWorkspace(int $organizationId): array
    {
        $now = CarbonImmutable::now();
        $today = $now->setTimezone('Africa/Dar_es_Salaam')->toDateString();
        $campaigns = Campaign::query()->where('organization_id', $organizationId)->select('campaigns.*')
            ->addSelect(['last_review_reason' => DB::table('campaign_reviews as r')->select('r.reason')
                ->where('r.organization_id', $organizationId)->whereColumn('r.campaign_id', 'campaigns.id')
                ->where('campaigns.status', 'draft')->orderByDesc('r.id')->limit(1)])
            ->withSum(['contributions as net_confirmed_minor' => fn ($q) => $q
                ->where('organization_id', $organizationId)->where('status', 'confirmed')], DB::raw('amount_minor - refunded_principal_minor'))
            ->latest()->orderByDesc('id')->limit(50)->get();
        if ($campaigns->isEmpty()) {
            return [];
        }

        $statuses = DB::table('contribution_installment_attempts as a')
            ->where('a.organization_id', $organizationId)
            ->selectRaw('MAX(a.id)')->whereColumn('a.contribution_installment_id', 'i.id');
        $retryable = "(c.status IS NULL OR c.status NOT IN ('confirmed', 'pending', 'review_required'))";
        $inFlight = "c.status IN ('pending', 'review_required')";
        $balances = DB::table('contribution_schedules as s')
            ->join('contribution_installments as i', fn ($join) => $join->on('i.contribution_schedule_id', '=', 's.id')
                ->on('i.organization_id', '=', 's.organization_id')->on('i.currency', '=', 's.currency'))
            ->leftJoin('contribution_installment_attempts as latest', fn ($join) => $join
                ->on('latest.contribution_installment_id', '=', 'i.id')->on('latest.organization_id', '=', 'i.organization_id')
                ->where('latest.id', '=', $statuses))
            ->leftJoin('contributions as c', fn ($join) => $join->on('c.id', '=', 'latest.contribution_id')
                ->on('c.organization_id', '=', 's.organization_id')->on('c.campaign_id', '=', 's.campaign_id')
                ->on('c.user_id', '=', 's.user_id')->on('c.currency', '=', 's.currency'))
            ->where('s.organization_id', $organizationId)->whereIn('s.campaign_id', $campaigns->modelKeys())
            ->groupBy('s.campaign_id', 's.currency')->select('s.campaign_id', 's.currency')
            ->selectRaw("SUM(CASE WHEN s.cancelled_at IS NULL AND $retryable AND i.due_on < ? THEN i.amount_minor ELSE 0 END) AS overdue_minor", [$today])
            ->selectRaw("SUM(CASE WHEN s.cancelled_at IS NULL AND $retryable AND i.due_on = ? THEN i.amount_minor ELSE 0 END) AS today_minor", [$today])
            ->selectRaw("SUM(CASE WHEN s.cancelled_at IS NULL AND $retryable AND i.due_on > ? THEN i.amount_minor ELSE 0 END) AS upcoming_minor", [$today])
            ->selectRaw("SUM(CASE WHEN $inFlight THEN i.amount_minor ELSE 0 END) AS processing_minor")
            ->get()->keyBy(fn ($row) => $row->campaign_id.':'.$row->currency);

        return array_values($campaigns->map(function (Campaign $campaign) use ($balances, $now): array {
            $amounts = $balances->get($campaign->id.':'.$campaign->currency);
            $open = $campaign->status === 'published' && (! $campaign->deadline || $campaign->deadline->gt($now));

            return [...$campaign->toArray(), 'net_confirmed_minor' => (int) $campaign->getAttribute('net_confirmed_minor'),
                'accepts_contributions' => $open,
                'overdue_minor' => $open ? (int) ($amounts->overdue_minor ?? 0) : 0,
                'today_minor' => $open ? (int) ($amounts->today_minor ?? 0) : 0,
                'upcoming_minor' => $open ? (int) ($amounts->upcoming_minor ?? 0) : 0,
                'processing_minor' => (int) ($amounts->processing_minor ?? 0)];
        })->all());
    }
}
