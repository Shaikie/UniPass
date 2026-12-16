<?php

namespace App\Domain\Payments;

use App\Domain\Organizations\SandboxInstitutionBilling;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ReconcileStatement
{
    public const HEADER = ['kind', 'reference', 'amount_minor', 'currency', 'provider_fee_minor'];

    /**
     * @param  resource  $stream  A normalized statement already obtained by the operator.
     * @return array{rows: int, expected: int, matched: int, issues: list<array{row: int|null, payment: int|null, issue: string}>, net_minor?: int, provider_fee_minor?: int, provider_fees?: array<string, int>, snapshot?: string}
     */
    public function compare(int $organization, string $provider, string $from, string $to, $stream, ?string $scope = null): array
    {
        $range = $this->range($provider, $from, $to);
        $this->validateScope($provider, $scope);
        $expected = DB::transaction(fn () => $this->expected($organization, $provider, $range, $scope));
        if (fgetcsv($stream, 2048, ',', '"', '') !== self::HEADER) {
            $this->invalid(__('Invalid statement header. Use the documented normalized CSV format.'));
        }
        $rows = 0;
        $matched = 0;
        $issues = [];
        $seen = [];
        $providerFees = [];
        while (($row = fgetcsv($stream, 2048, ',', '"', '')) !== false) {
            $rows++;
            if ($rows > 10000) {
                $this->invalid(__('Use no more than 10,000 statement rows per report.'));
            }
            if (count($row) !== 5 || ! in_array($row[0], ['charge', 'refund'], true)
                || ! preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.:-]{0,119}$/D', (string) $row[1])
                || ! preg_match('/^[A-Z]{3}$/D', (string) $row[3])) {
                $this->invalid(__('Invalid data at CSV row :row.', ['row' => $rows + 1]));
            }
            [$kind, $ref, $amount, $currency, $cost] = $row;
            $amount = $this->minor($amount, $rows + 1);
            $cost = $this->minor($cost, $rows + 1);
            if ($amount < 1 || $cost > $amount) {
                $this->invalid(__('Invalid amount or fee at CSV row :row.', ['row' => $rows + 1]));
            }
            $key = $kind.':'.$ref;
            if (isset($seen[$key])) {
                $issues[] = ['row' => $rows + 1, 'payment' => null, 'issue' => 'duplicate_statement_entry'];

                continue;
            }
            $seen[$key] = true;
            $local = $expected[$key] ?? null;
            // Only the synthetic checkout settlement can recognize a fee from
            // the statement. Pre-allocated costs must never be posted again.
            $importableFee = $scope === 'checkout' && $kind === 'charge' && ($local['cost'] ?? null) === 0;
            if (! $local) {
                $issues[] = ['row' => $rows + 1, 'payment' => null, 'issue' => 'missing_local_entry'];
            } elseif ($local['amount'] !== $amount || $local['currency'] !== $currency || (! $importableFee && $local['cost'] !== $cost)) {
                $issues[] = ['row' => $rows + 1, 'payment' => $local['payment'], 'issue' => 'amount_currency_or_fee_mismatch'];
            } else {
                $matched++;
                if ($importableFee && $cost > 0) {
                    $providerFees[$key] = $cost;
                }
            }
        }
        foreach ($expected as $key => $entry) {
            if (! isset($seen[$key])) {
                $issues[] = ['row' => null, 'payment' => $entry['payment'], 'issue' => 'missing_statement_entry'];
            }
        }

        return ['rows' => $rows, 'expected' => count($expected), 'matched' => $matched, 'issues' => $issues,
            ...($scope !== null ? $this->snapshot($expected, $providerFees) : [])];
    }

    /**
     * @param  array{string, string}  $range
     * @return array<string, array{payment: int, amount: int, currency: string, cost: int}>
     */
    private function expected(int $organization, string $provider, array $range, ?string $scope = null): array
    {
        $entries = [];
        $add = function (string $kind, ?string $reference, int $payment, int $amount, string $currency, int $cost) use (&$entries) {
            $key = $kind.':'.$reference;
            if (! $reference || isset($entries[$key]) || count($entries) >= 10000) {
                $this->invalid(__('A local reference is missing or duplicated, or the local window exceeds 10,000 entries.'));
            }
            $entries[$key] = compact('payment', 'amount', 'currency', 'cost');
        };
        if ($scope === null || $scope === 'checkout') {
            $base = fn () => DB::table('payment_intents as p')->where('p.organization_id', $organization)->where('p.provider', $provider);
            $confirmed = $base()->whereIn('p.status', ['confirmed', 'refunded'])->where('p.amount_minor', '>', 0)
                ->whereRaw('COALESCE(p.confirmed_at, p.created_at) BETWEEN ? AND ?', $range)
                ->cursor();
            foreach ($confirmed as $p) {
                $add('charge', $p->provider_reference, (int) $p->id, (int) $p->amount_minor, $p->currency, (int) $p->provider_cost_minor);
            }
            if ($scope === null) {
                $late = $base()->whereIn('p.status', ['review_required', 'compensated'])->where('p.amount_minor', '>', 0)
                    ->whereRaw("(SELECT MIN(e.received_at) FROM payment_events e WHERE e.payment_intent_id = p.id AND e.event_type = 'payment.confirmed') BETWEEN ? AND ?", $range)
                    ->cursor();
                foreach ($late as $p) {
                    if ($p->status === 'review_required') {
                        $this->invalid(__('Resolve late payment #:id in the finance workspace before reconciling this window.', ['id' => $p->id]));
                    }
                    $add('charge', $p->provider_reference, (int) $p->id, (int) $p->amount_minor, $p->currency, (int) $p->provider_cost_minor);
                }
            }
            $refunded = $base()->join('refunds as r', fn ($q) => $q->on('r.payment_intent_id', '=', 'p.id')->on('r.organization_id', '=', 'p.organization_id'))
                ->whereIn('p.status', $scope === null ? ['confirmed', 'refunded', 'compensated'] : ['confirmed', 'refunded'])->where('r.status', 'completed')->whereBetween('r.decided_at', $range)
                ->select('p.id', 'p.metadata', 'r.amount_minor', 'r.currency', 'r.provider_reference')->cursor();
            foreach ($refunded as $r) {
                $data = json_decode($r->metadata ?? '{}', true);
                // Refund cost is currently zero in the normalized contract, until tracked separately per provider.
                $add('refund', $r->provider_reference ?? $data['refund_reference'] ?? null, (int) $r->id, (int) $r->amount_minor, $r->currency, 0);
            }
        }
        if ($scope === 'checkout') {
            return $entries;
        }

        if ($scope === null || $scope === 'marketplace') {
            foreach (DB::table('market_payments')->where('organization_id', $organization)->where('provider', $provider)
                ->whereBetween('created_at', $range)->cursor() as $market) {
                if ($scope === 'marketplace') {
                    $this->requireClearing($organization, (int) $market->ledger_transaction_id, (int) $market->amount_minor, $market->currency, 'debit');
                }
                $add('charge', $market->provider_reference, (int) $market->id, (int) $market->amount_minor, $market->currency, 0);
            }
            foreach (DB::table('market_refunds as r')->join('market_payments as p', fn ($q) => $q->on('p.id', '=', 'r.payment_id')
                ->on('p.organization_id', '=', 'r.organization_id'))->where('r.organization_id', $organization)
                ->where('p.provider', $provider)->where('r.status', 'completed')->whereBetween('r.updated_at', $range)
                ->select('p.id', 'p.amount_minor', 'p.currency', 'r.provider_reference', 'r.ledger_transaction_id')->cursor() as $market) {
                if ($scope === 'marketplace') {
                    $this->requireClearing($organization, (int) $market->ledger_transaction_id, (int) $market->amount_minor, $market->currency, 'credit');
                }
                $add('refund', $market->provider_reference, (int) $market->id, (int) $market->amount_minor, $market->currency, 0);
            }
        }
        if (($scope === null || $scope === 'institution') && $provider === 'sandbox') {
            foreach (DB::table('institution_plan_invoices')->where('organization_id', $organization)->where('status', 'sandbox_settled')
                ->where('amount_minor', '>', 0)->whereBetween('settled_at', $range)
                ->when($scope === 'institution', fn ($query) => $query->whereNotNull('ledger_transaction_id'))->cursor() as $invoice) {
                if ($scope === 'institution') {
                    $this->requireClearing($organization, (int) $invoice->ledger_transaction_id, (int) $invoice->amount_minor, $invoice->currency, 'debit', SandboxInstitutionBilling::CLEARING);
                }
                $add('charge', $invoice->sandbox_reference, (int) $invoice->id, (int) $invoice->amount_minor, $invoice->currency, 0);
            }
        }

        return $entries;
    }

    private function requireClearing(int $organization, int $transaction, int $amount, string $currency, string $direction, string $account = 'CASH_CLEARING'): void
    {
        $matches = DB::table('ledger_entries as e')->join('ledger_accounts as a', 'a.id', '=', 'e.ledger_account_id')
            ->join('ledger_transactions as t', 't.id', '=', 'e.ledger_transaction_id')
            ->where(['t.id' => $transaction, 't.organization_id' => $organization, 'a.organization_id' => $organization,
                'a.code' => $account, 'a.currency' => $currency, 'e.currency' => $currency,
                'e.direction' => $direction, 'e.amount_minor' => $amount])->count();
        if ($matches !== 1) {
            $this->invalid(__('A charge or refund does not match its clearing ledger.'));
        }
    }

    private function validateScope(string $provider, ?string $scope): void
    {
        if ($scope !== null && ($provider !== 'sandbox' || ! in_array($scope, ['checkout', 'marketplace', 'institution'], true))) {
            $this->invalid(__('Choose an eligible sandbox settlement scope.'));
        }
    }

    /**
     * @param  array<string, int>  $providerFees
     * @return array{net_minor: int, provider_fee_minor: int, provider_fees: array<string, int>, snapshot: string}
     */
    public function settlementSnapshot(int $organization, string $from, string $to, string $scope, array $providerFees = []): array
    {
        $this->validateScope('sandbox', $scope);

        if ($scope !== 'checkout' && $providerFees !== []) {
            $this->invalid(__('Provider fees can only be rehearsed for sandbox checkout.'));
        }

        return $this->snapshot($this->expected($organization, 'sandbox', $this->range('sandbox', $from, $to), $scope), $providerFees);
    }

    /** @param array<string, array{payment: int, amount: int, currency: string, cost: int}> $expected
     * @param  array<string, int>  $providerFees
     * @return array{net_minor: int, provider_fee_minor: int, provider_fees: array<string, int>, snapshot: string}
     */
    private function snapshot(array $expected, array $providerFees): array
    {
        ksort($expected, SORT_STRING);
        ksort($providerFees, SORT_STRING);
        foreach ($providerFees as $key => $cost) {
            if (! str_starts_with($key, 'charge:') || ! isset($expected[$key]) || $cost < 1 || $cost > $expected[$key]['amount']) {
                $this->invalid(__('The provider fee does not match an eligible charge.'));
            }
        }
        $gross = 0;
        foreach ($expected as $key => $entry) {
            if ($entry['currency'] !== 'TZS' || $entry['cost'] !== 0 || $entry['amount'] < 1 || $entry['amount'] > 10000000000000) {
                $this->invalid(__('Sandbox settlement requires bounded TZS entries without previously allocated provider costs.'));
            }
            $gross += str_starts_with($key, 'charge:') ? $entry['amount'] : -$entry['amount'];
        }

        $fees = array_sum($providerFees);
        // Preserve zero-fee snapshots for existing requests and posted batches.
        $fingerprint = $providerFees === [] ? $expected : ['entries' => $expected, 'statement_fees' => $providerFees];

        return ['net_minor' => $gross - $fees, 'provider_fee_minor' => $fees, 'provider_fees' => $providerFees,
            'snapshot' => hash('sha256', json_encode($fingerprint, JSON_THROW_ON_ERROR))];
    }

    /** @return array{string, string} */
    private function range(string $provider, string $from, string $to): array
    {
        $start = $this->date($from);
        $end = $this->date($to);
        if ($end->lessThan($start) || $start->diffInDays($end) > 30 || ! preg_match('/^[a-z][a-z0-9_-]{1,29}$/D', $provider)) {
            $this->invalid(__('Use a valid provider code and a date range of at most 31 days.'));
        }

        return [$start->utc()->toDateTimeString(), $end->addDay()->utc()->subSecond()->toDateTimeString()];
    }

    private function date(string $value): CarbonImmutable
    {
        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $value, 'Africa/Dar_es_Salaam');
            if ($date && $date->toDateString() === $value) {
                return $date;
            }
        } catch (\InvalidArgumentException) {
        }
        $this->invalid(__('Dates must be valid YYYY-MM-DD values in East Africa Time.'));
    }

    private function minor(?string $value, int $row): int
    {
        if ($value === null || ! preg_match('/^(0|[1-9][0-9]{0,14})$/D', $value)) {
            $this->invalid(__('Use non-negative whole minor units at CSV row :row.', ['row' => $row]));
        }

        return (int) $value;
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['statement' => $message]);
    }
}
