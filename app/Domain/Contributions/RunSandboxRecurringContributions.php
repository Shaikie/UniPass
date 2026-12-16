<?php

namespace App\Domain\Contributions;

use App\Domain\Payments\PaymentGateway;
use App\Domain\Payments\SandboxGateway;
use App\Models\Campaign;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class RunSandboxRecurringContributions
{
    public function __construct(private MakeContribution $contribute, private PaymentGateway $gateway) {}

    public static function enabled(): bool
    {
        return app()->environment(['local', 'testing']) && config('unipass.payment_mode') === 'sandbox' && config('unipass.sandbox_recurring_contributions');
    }

    /** @return array{started: int, skipped: int} */
    public function run(): array
    {
        $started = 0;
        $skipped = 0;
        if (! self::enabled() || ! $this->gateway instanceof SandboxGateway) {
            return compact('started', 'skipped');
        }
        $today = CarbonImmutable::today('Africa/Dar_es_Salaam')->toDateString();
        $due = DB::table('contribution_installments as i')
            ->join('contribution_schedules as s', fn ($join) => $join->on('s.id', '=', 'i.contribution_schedule_id')->on('s.organization_id', '=', 'i.organization_id'))
            ->where('i.due_on', $today)->where('s.kind', 'monthly')->whereNotNull('s.sandbox_auto_limit_minor')->whereNull('s.cancelled_at')
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('contribution_installment_attempts as a')
                ->whereColumn('a.contribution_installment_id', 'i.id')->whereColumn('a.organization_id', 'i.organization_id'))
            ->select(['i.id', 'i.contribution_schedule_id as schedule_id'])->lazyById(100, 'i.id', 'id');
        foreach ($due as $item) {
            try {
                $paid = $this->pay((int) $item->schedule_id, (int) $item->id, $today);
                $started += (int) $paid;
                $skipped += (int) ! $paid;
            } catch (HttpExceptionInterface $exception) {
                if (! in_array($exception->getStatusCode(), [409, 422, 503], true)) {
                    throw $exception;
                }
                $skipped++;
            }
        }

        return compact('started', 'skipped');
    }

    private function pay(int $schedule, int $installment, string $today): bool
    {
        return DB::transaction(function () use ($schedule, $installment, $today) {
            $plan = DB::table('contribution_schedules')->where('id', $schedule)->lockForUpdate()->first();
            if (! $plan || $plan->cancelled_at !== null || $plan->kind !== 'monthly' || (int) $plan->sandbox_auto_limit_minor < 1) {
                return false;
            }
            $item = DB::table('contribution_installments')->where([
                'id' => $installment, 'organization_id' => $plan->organization_id, 'contribution_schedule_id' => $plan->id, 'due_on' => $today,
            ])->first();
            if (! $item || DB::table('contribution_installment_attempts')->where([
                'organization_id' => $plan->organization_id, 'contribution_installment_id' => $installment,
            ])->exists()) {
                return false;
            }
            $campaign = Campaign::query()->where('organization_id', $plan->organization_id)->whereKey((int) $plan->campaign_id)->lockForUpdate()->first();
            if (! $campaign || $campaign->currency !== $item->currency || $campaign->currency !== $plan->currency
                || ! DB::table('organizations')->where('id', $plan->organization_id)->where('status', 'active')->exists()
                || ! DB::table('users')->where('id', $plan->user_id)->whereNotNull('email_verified_at')->exists()) {
                return false;
            }
            // The same row lock and initial request key as a member's manual checkout.
            $key = hash_hmac('sha256', 'schedule:'.$plan->id.':'.$item->id.':first', (string) config('app.key'));
            $record = $this->contribute->execute($campaign, (int) $plan->user_id, (int) $item->amount_minor, false,
                $key, maximumTotal: (int) $plan->sandbox_auto_limit_minor);
            DB::table('contribution_installment_attempts')->insert([
                'organization_id' => $plan->organization_id, 'contribution_installment_id' => $installment, 'contribution_id' => $record->id,
            ]);

            return true;
        }, 3);
    }
}
