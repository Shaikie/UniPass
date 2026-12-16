<?php

namespace App\Http\Controllers;

use App\Domain\Audit\AuditRecorder;
use App\Domain\Contributions\MakeContribution;
use App\Domain\Contributions\RunSandboxRecurringContributions;
use App\Domain\Fees\CheckoutFees;
use App\Models\Campaign;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response;

final class ContributionScheduleController extends Controller
{
    public function __construct(private AuditRecorder $audit) {}

    public function index(Request $request, CheckoutFees $fees): InertiaResponse
    {
        $plans = DB::table('contribution_schedules as s')->join('campaigns as c', fn ($join) => $join->on('c.id', '=', 's.campaign_id')->on('c.organization_id', '=', 's.organization_id'))
            ->where('s.user_id', $this->authenticatedUser($request)->id)->orderByDesc('s.id')
            ->paginate(15, ['s.id', 's.kind', 's.organization_id', 's.cancelled_at', 's.sandbox_auto_limit_minor', 'c.title', 'c.fee_type']);
        $plans->through(function ($plan) use ($fees) {
            $settings = $fees->settings((int) $plan->organization_id, 'contribution', $plan->fee_type);
            $plan->installments = DB::table('contribution_installments')->where([
                'contribution_schedule_id' => $plan->id, 'organization_id' => $plan->organization_id,
            ])->orderBy('sequence')->get()->map(function ($item) use ($fees, $settings) {
                $attempt = $this->latestAttempt($item);
                $item->status = $attempt->status ?? 'scheduled';
                $item->refunded_principal_minor = (int) ($attempt->refunded_principal_minor ?? 0);
                $item->quote = $fees->quote((int) $item->amount_minor, $settings);

                return $item;
            });

            return $plan;
        });

        return Inertia::render('ContributionSchedules', ['user' => $this->authenticatedUser($request)->only('name'), 'plans' => $plans,
            'sandboxAutoEnabled' => RunSandboxRecurringContributions::enabled(),
            'today' => CarbonImmutable::today('Africa/Dar_es_Salaam')->toDateString()]);
    }

    public function create(Request $request, Campaign $campaign): JsonResponse
    {
        $data = $request->validate([
            'kind' => 'required|in:installments,monthly', 'amount_minor' => 'required|integer|min:1|max:100000000',
            'count' => 'required|integer|min:2|max:24', 'key' => 'required|string|max:120',
            'sandbox_auto_limit_minor' => 'sometimes|required|integer|min:1|max:200000000',
        ]);
        $owner = (int) $this->authenticatedUser($request)->id;
        $key = hash('sha256', $data['key']);
        $limit = isset($data['sandbox_auto_limit_minor']) ? (int) $data['sandbox_auto_limit_minor'] : null;
        $fingerprint = hash('sha256', json_encode([(int) $campaign->id, $data['kind'], (int) $data['amount_minor'], (int) $data['count'],
            ...($limit === null ? [] : [$limit]),
        ], JSON_THROW_ON_ERROR));
        abort_if($limit !== null && (! RunSandboxRecurringContributions::enabled() || ! $this->authenticatedUser($request)->hasVerifiedEmail()
            || $data['kind'] !== 'monthly' || $limit < (int) $data['amount_minor']), 422, __('Use a verified account and a valid monthly sandbox limit.'));

        return DB::transaction(function () use ($campaign, $data, $owner, $key, $fingerprint, $limit) {
            $campaign = Campaign::query()->lockForUpdate()->findOrFail($campaign->id);
            $base = ['organization_id' => $campaign->organization_id, 'user_id' => $owner, 'request_hash' => $key];
            $prior = DB::table('contribution_schedules')->where($base)->first();
            if ($prior) {
                abort_unless($prior->request_fingerprint === $fingerprint, 409, __('This request key is already in use.'));

                return response()->json(['id' => $prior->id]);
            }
            abort_unless($campaign->status === 'published' && (! $campaign->deadline || ! now()->gte($campaign->deadline)), 409, __('The campaign is closed.'));
            $count = (int) $data['count'];
            $amount = (int) $data['amount_minor'];
            $monthly = $data['kind'] === 'monthly';
            abort_if(! $monthly && $campaign->fixed_amount_minor !== null, 422, __('Fixed amount campaigns cannot be split into installments.'));
            abort_if($monthly && $campaign->fixed_amount_minor !== null && $campaign->fixed_amount_minor !== $amount, 422, __('Enter the fixed contribution amount per month.'));
            abort_if(! $monthly && $amount < $count, 422, __('Each installment must be at least one shilling.'));
            $first = CarbonImmutable::today('Africa/Dar_es_Salaam');
            $due = fn (int $i) => $monthly ? $first->addMonthsNoOverflow($i) : $first->addWeeks($i);
            abort_if($campaign->deadline && $due($count - 1)->gte($campaign->deadline), 422, __('The final due date must be before the campaign closes.'));
            $id = DB::table('contribution_schedules')->insertGetId([...$base,
                'campaign_id' => $campaign->id, 'kind' => $data['kind'], 'currency' => $campaign->currency,
                'request_fingerprint' => $fingerprint, 'sandbox_auto_limit_minor' => $limit, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $rows = [];
            for ($i = 0; $i < $count; $i++) {
                $rows[] = ['organization_id' => $campaign->organization_id, 'contribution_schedule_id' => $id,
                    'sequence' => $i + 1, 'currency' => $campaign->currency, 'due_on' => $due($i)->toDateString(),
                    'amount_minor' => $monthly ? $amount : intdiv($amount, $count) + (int) ($i < $amount % $count),
                ];
            }
            DB::table('contribution_installments')->insert($rows);
            $this->audit->record('contribution.schedule.created', 'contribution_schedule', $id, null,
                ['kind' => $data['kind'], 'count' => $count, 'sandbox_auto_limit_minor' => $limit], (int) $campaign->organization_id);

            return response()->json(['id' => $id], 201);
        }, 3);
    }

    public function pay(Request $request, int $schedule, int $installment, MakeContribution $contribute): JsonResponse
    {
        $data = $request->validate(['expected_total_minor' => 'required|integer|min:1|max:200000000']);

        return DB::transaction(function () use ($request, $schedule, $installment, $contribute, $data) {
            $plan = $this->ownedPlan($request, $schedule);
            $item = DB::table('contribution_installments')->where(['id' => $installment, 'contribution_schedule_id' => $plan->id, 'organization_id' => $plan->organization_id])->first();
            abort_unless($item !== null, 404);
            $latest = $this->latestAttempt($item);
            if ($latest && in_array($latest->status, ['confirmed', 'pending', 'review_required'], true)) {
                return response()->json(['status' => $latest->status]);
            }
            abort_if($plan->cancelled_at !== null, 409, __('This schedule is cancelled.'));
            abort_if($item->due_on > CarbonImmutable::today('Africa/Dar_es_Salaam')->toDateString(), 409, __('This installment is not due yet.'));
            $campaign = Campaign::query()->where('organization_id', $plan->organization_id)->where('id', $plan->campaign_id)->firstOrFail();
            $record = $contribute->execute($campaign, (int) $plan->user_id, (int) $item->amount_minor, false,
                hash_hmac('sha256', 'schedule:'.$plan->id.':'.$item->id.':'.($latest->attempt_id ?? 'first'), (string) config('app.key')), (int) $data['expected_total_minor']);
            DB::table('contribution_installment_attempts')->insert(['organization_id' => $plan->organization_id,
                'contribution_installment_id' => $item->id, 'contribution_id' => $record->id]);

            return response()->json(['status' => $record->status], 201);
        }, 3);
    }

    public function cancel(Request $request, int $schedule): Response
    {
        return DB::transaction(function () use ($request, $schedule) {
            $plan = $this->ownedPlan($request, $schedule);
            if (! $plan->cancelled_at) {
                DB::table('contribution_schedules')->where(['id' => $plan->id, 'organization_id' => $plan->organization_id, 'user_id' => $plan->user_id])
                    ->update(['cancelled_at' => now(), 'updated_at' => now()]);
                $this->audit->record('contribution.schedule.cancelled', 'contribution_schedule', $plan->id, null, null, (int) $plan->organization_id);
            }

            return response()->noContent();
        }, 3);
    }

    private function ownedPlan(Request $request, int $id): \stdClass
    {
        $plan = DB::table('contribution_schedules')->where(['id' => $id, 'user_id' => $this->authenticatedUser($request)->id])->lockForUpdate()->first();
        abort_unless($plan !== null, 404);

        return $plan;
    }

    private function latestAttempt(\stdClass $item): ?\stdClass
    {
        return DB::table('contribution_installment_attempts as a')
            ->join('contributions as c', fn ($join) => $join->on('c.id', '=', 'a.contribution_id')->on('c.organization_id', '=', 'a.organization_id'))
            ->where(['a.organization_id' => $item->organization_id, 'a.contribution_installment_id' => $item->id])
            ->orderByDesc('a.id')->first(['a.id as attempt_id', 'c.status', 'c.refunded_principal_minor']);
    }
}
