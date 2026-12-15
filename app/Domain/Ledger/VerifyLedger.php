<?php

namespace App\Domain\Ledger;

use Illuminate\Support\Facades\DB;

final class VerifyLedger
{
    /** @return list<array{transaction_id: int, organization_id: int}> */
    public function violations(?int $organization, int $limit = 100): array
    {
        return array_values(DB::table('ledger_transactions as t')->leftJoin('ledger_entries as e', 'e.ledger_transaction_id', '=', 't.id')
            ->leftJoin('ledger_accounts as a', 'a.id', '=', 'e.ledger_account_id')
            ->when($organization !== null, fn ($q) => $q->where('t.organization_id', $organization))
            ->select('t.id', 't.organization_id')->groupBy('t.id', 't.organization_id')
            ->havingRaw("
                COUNT(e.id) < 2
                OR COUNT(DISTINCT e.currency) > 1
                OR COUNT(DISTINCT e.ledger_account_id) < 2
                OR SUM(CASE WHEN e.direction = 'debit' THEN e.amount_minor ELSE 0 END) <>
                   SUM(CASE WHEN e.direction = 'credit' THEN e.amount_minor ELSE 0 END)
                OR SUM(CASE WHEN a.id IS NULL OR a.organization_id <> t.organization_id OR a.currency <> e.currency
                            OR e.direction NOT IN ('debit', 'credit') THEN 1 ELSE 0 END) > 0
            ")
            ->orderBy('t.id')->limit($limit)->get()->map(fn ($row) => [
                'transaction_id' => (int) $row->id, 'organization_id' => (int) $row->organization_id,
            ])->all());
    }
}
