<?php

namespace App\Domain\Payments;

use App\Domain\Audit\AuditRecorder;
use App\Domain\Ledger\PilotAccounts;
use App\Domain\Ledger\PostLedgerTransaction;
use App\Domain\Organizations\OrganizationAuthorization;
use App\Domain\Organizations\SandboxInstitutionBilling;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use stdClass;

final class SandboxCheckoutSettlement
{
    public function __construct(
        private ReconcileStatement $statement,
        private OrganizationAuthorization $access,
        private AuditRecorder $audit,
        private PostLedgerTransaction $ledger,
    ) {}

    public static function enabled(): bool
    {
        return app()->environment(['local', 'testing']) && config('unipass.payment_mode') === 'sandbox';
    }

    public function propose(int $organization, int $actor, string $reference, string $from, string $to, string $csv, string $scope = 'checkout'): stdClass
    {
        abort_unless(self::enabled(), 404);
        abort_unless($this->access->forOrganization($organization, $actor, 'finance.view'), 403);
        abort_unless(in_array($scope, ['checkout', 'marketplace', 'institution'], true), 422, 'Choose an eligible settlement scope.');
        abort_if($to >= now('Africa/Dar_es_Salaam')->toDateString(), 422, 'Use a closed settlement period.');
        $file = fopen('php://temp', 'w+');
        if ($file === false) {
            throw new \RuntimeException('Could not open temporary reconciliation data.');
        }
        try {
            if (fwrite($file, $csv) !== strlen($csv) || ! rewind($file)) {
                throw new \RuntimeException('Could not read reconciliation data.');
            }
            $report = $this->statement->compare($organization, 'sandbox', $from, $to, $file, $scope);
        } finally {
            fclose($file);
        }
        if ($report['issues'] !== [] || $report['matched'] === 0 || ! isset($report['net_minor'], $report['snapshot']) || $report['net_minor'] <= 0) {
            throw ValidationException::withMessages(['statement' => 'The statement must fully match eligible checkout entries and have a positive net amount.']);
        }

        return DB::transaction(function () use ($organization, $actor, $reference, $from, $to, $report, $scope) {
            $this->lock($organization, $actor, 'finance.view');
            $current = $this->statement->settlementSnapshot($organization, $from, $to, $scope);
            abort_unless($current['snapshot'] === $report['snapshot'], 409, 'The statement changed; reconcile again.');
            $existing = $this->query($organization)->where('reference', $reference)->first();
            if ($existing !== null) {
                abort_unless($existing->snapshot === $current['snapshot'] && $existing->from_date === $from && $existing->to_date === $to
                    && $existing->scope === $scope && (int) $existing->requested_by === $actor, 409, 'This settlement reference is already in use.');

                return $existing;
            }
            abort_if($this->query($organization)->where('scope', $scope)->whereIn('status', ['requested', 'posted'])
                ->where('from_date', '<=', $to)->where('to_date', '>=', $from)->exists(), 409, 'An active settlement already covers these dates.');
            $id = $this->query($organization)->insertGetId([
                'organization_id' => $organization, 'scope' => $scope, 'reference' => $reference, 'from_date' => $from, 'to_date' => $to,
                'snapshot' => $current['snapshot'], 'amount_minor' => $current['net_minor'], 'requested_by' => $actor,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit->record('sandbox_settlement.requested', 'sandbox_checkout_settlement', $id, null, ['amount_minor' => $current['net_minor'], 'scope' => $scope], $organization);

            return $this->query($organization)->where('id', $id)->firstOrFail();
        }, 3);
    }

    public function decide(int $organization, int $actor, int $id, bool $approve): stdClass
    {
        abort_unless(self::enabled(), 404);
        abort_unless($this->access->forOrganization($organization, $actor, 'refunds.decide'), 403);

        return DB::transaction(function () use ($organization, $actor, $id, $approve) {
            $this->lock($organization, $actor, 'refunds.decide');
            $batch = $this->query($organization)->where('id', $id)->lockForUpdate()->firstOrFail();
            abort_if((int) $batch->requested_by === $actor, 403, 'A separate finance approver must decide.');
            $status = $approve ? 'posted' : 'rejected';
            if ($batch->status === $status) {
                return $batch;
            }
            abort_unless($batch->status === 'requested', 409, 'This settlement has already been decided.');
            $transaction = null;
            if ($approve) {
                $snapshot = $this->statement->settlementSnapshot($organization, $batch->from_date, $batch->to_date, $batch->scope);
                abort_unless(hash_equals($batch->snapshot, $snapshot['snapshot']) && (int) $batch->amount_minor === $snapshot['net_minor'],
                    409, 'The statement changed; reject this batch and reconcile again.');
                $institutional = $batch->scope === 'institution';
                $clearing = $institutional
                    ? (int) DB::table('ledger_accounts')->where([
                        'organization_id' => $organization, 'code' => SandboxInstitutionBilling::CLEARING, 'currency' => 'TZS', 'type' => 'asset',
                    ])->firstOrFail(['id'])->id
                    : app(PilotAccounts::class)->forOrganization($organization, 'TZS')['CASH_CLEARING'];
                $settledCode = $institutional ? 'SBX_INVOICE_SETTLED_CASH' : 'SANDBOX_SETTLED_CASH';
                $settledName = $institutional ? 'Sandbox invoice settled cash' : 'Sandbox settled cash';
                $totals = DB::table('ledger_entries')->where('ledger_account_id', $clearing)
                    ->groupBy('direction')->selectRaw('direction, SUM(amount_minor) AS total')->pluck('total', 'direction');
                $balance = (int) ($totals['debit'] ?? 0) - (int) ($totals['credit'] ?? 0);
                abort_if($balance < (int) $batch->amount_minor, 409, 'The sandbox clearing balance is insufficient.');
                DB::table('ledger_accounts')->insertOrIgnore([
                    'organization_id' => $organization, 'code' => $settledCode, 'name' => $settledName,
                    'type' => 'asset', 'currency' => 'TZS', 'created_at' => now(), 'updated_at' => now(),
                ]);
                $settled = (int) DB::table('ledger_accounts')->where([
                    'organization_id' => $organization, 'code' => $settledCode, 'currency' => 'TZS',
                ])->value('id');
                $transaction = $this->ledger->execute($organization, 'Sandbox '.$batch->scope.' settlement '.$id, $settled, $clearing, (int) $batch->amount_minor);
            }
            $this->query($organization)->where('id', $id)->update([
                'status' => $status, 'decided_at' => now(), 'decided_by' => $actor, 'ledger_transaction_id' => $transaction, 'updated_at' => now(),
            ]);
            $this->audit->record('sandbox_settlement.'.$status, 'sandbox_checkout_settlement', $id, ['status' => 'requested'], ['status' => $status], $organization);

            return $this->query($organization)->where('id', $id)->firstOrFail();
        }, 3);
    }

    private function lock(int $organization, int $actor, string $ability): void
    {
        // Lock before the first consistent read so a waiting MySQL writer sees the preceding batch.
        DB::table('organizations')->where('id', $organization)->where('status', 'active')->lockForUpdate()->firstOrFail();
        abort_unless($this->access->forOrganization($organization, $actor, $ability), 403);
    }

    private function query(int $organization): Builder
    {
        return DB::table('sandbox_checkout_settlements')->where('organization_id', $organization);
    }
}
