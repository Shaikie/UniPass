<?php

namespace App\Http\Controllers;

use App\Domain\Organizations\OrganizationAuthorization;
use App\Models\Campaign;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

final class CampaignParticipationController extends Controller
{
    public function show(Request $request, Campaign $campaign): Response
    {
        $user = $this->authenticatedUser($request);
        $target = $this->target($campaign);
        $row = $this->balances($campaign)->where('p.user_id', $user->id)->first();
        $eligible = $this->eligible($campaign, $user);
        abort_unless($row || $campaign->status === 'published', 404);

        $response = Inertia::render('CampaignParticipation', [
            'user' => $user->only('name'), 'campaign' => $campaign->only(['id', 'title', 'currency']),
            'target' => $target, 'eligible' => $eligible, 'participant' => $row ? $this->present($row, $target) : null,
        ])->toResponse($request);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    public function join(Request $request, Campaign $campaign): Response
    {
        $user = $this->authenticatedUser($request);
        $request->validate(['consent' => 'accepted']);
        DB::transaction(function () use ($campaign, $user): void {
            $locked = Campaign::query()->lockForUpdate()->findOrFail($campaign->id);
            $this->target($locked);
            abort_unless($this->eligible($locked, $user), 403, __('This campaign is not open for participation.'));
            DB::table('campaign_participants')->insertOrIgnore([
                'organization_id' => $locked->organization_id, 'campaign_id' => $locked->id,
                'user_id' => $user->id, 'reference' => Str::random(26),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }, 3);

        return response()->noContent();
    }

    public function leave(Request $request, Campaign $campaign): Response
    {
        $userId = $this->authenticatedUser($request)->id;
        DB::transaction(function () use ($campaign, $userId): void {
            $locked = Campaign::query()->lockForUpdate()->findOrFail($campaign->id);
            DB::table('campaign_participants')->where([
                'organization_id' => $locked->organization_id, 'campaign_id' => $locked->id, 'user_id' => $userId,
            ])->delete();
        }, 3);

        return response()->noContent();
    }

    public function roster(Request $request, Organization $organization, Campaign $campaign, OrganizationAuthorization $authorization): Response
    {
        $user = $this->authenticatedUser($request);
        abort_unless($campaign->organization_id === $organization->id, 404);
        abort_unless($user->hasVerifiedEmail() && $authorization->forOrganization($organization->id, $user->id, 'campaigns.manage'), 403);
        $target = $this->target($campaign);
        $data = $request->validate(['payment' => 'sometimes|in:all,paid,partial,outstanding']);
        $filter = (string) ($data['payment'] ?? 'all');
        $rows = DB::query()->fromSub($this->balances($campaign), 'participants');
        match ($filter) {
            'paid' => $rows->where('net_minor', '>=', $target),
            'partial' => $rows->where('net_minor', '>', 0)->where('net_minor', '<', $target),
            'outstanding' => $rows->where('net_minor', '=', 0),
            default => $rows,
        };
        $page = $rows->orderBy('reference')->simplePaginate(25)->appends(['payment' => $filter]);
        $participants = ['data' => array_map(fn ($row) => $this->present($row, $target), $page->items()),
            'prev_page_url' => $page->previousPageUrl(), 'next_page_url' => $page->nextPageUrl(),
        ];

        $response = Inertia::render('CampaignRoster', [
            'user' => $user->only('name'), 'organization' => $organization->only(['id', 'name']),
            'campaign' => $campaign->only(['id', 'title', 'currency']), 'target' => $target,
            'payment' => $filter, 'participants' => $participants,
        ])->toResponse($request);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    private function target(Campaign $campaign): int
    {
        $amount = $campaign->fixed_amount_minor;
        abort_unless($amount !== null && $amount > 0 && in_array($campaign->status, ['published', 'closed'], true), 404);

        return $amount;
    }

    private function eligible(Campaign $campaign, User $user): bool
    {
        return $user->hasVerifiedEmail() && $campaign->status === 'published' && (! $campaign->deadline || $campaign->deadline->isFuture())
            && DB::table('memberships as m')->join('organizations as o', 'o.id', '=', 'm.organization_id')
                ->where(['m.organization_id' => $campaign->organization_id, 'm.user_id' => $user->id, 'm.status' => 'active', 'o.status' => 'active'])->exists();
    }

    private function balances(Campaign $campaign): Builder
    {
        $totals = DB::table('contributions as c')->selectRaw('COALESCE(SUM(c.amount_minor - c.refunded_principal_minor), 0)')
            ->whereColumn('c.user_id', 'p.user_id')->where([
                'c.organization_id' => $campaign->organization_id, 'c.campaign_id' => $campaign->id,
                'c.currency' => $campaign->currency, 'c.status' => 'confirmed', 'c.anonymous' => false,
            ]);

        return DB::table('campaign_participants as p')->where(['p.organization_id' => $campaign->organization_id, 'p.campaign_id' => $campaign->id])
            ->select('p.reference')->selectSub($totals, 'net_minor');
    }

    /** @return array{reference:string,net_minor:int,status:string} */
    private function present(\stdClass $row, int $target): array
    {
        $net = (int) $row->net_minor;

        return ['reference' => (string) $row->reference, 'net_minor' => $net,
            'status' => $net >= $target ? 'paid' : ($net > 0 ? 'partial' : 'outstanding')];
    }
}
