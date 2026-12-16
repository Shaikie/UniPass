<?php

namespace App\Domain\Ledger;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PostLedgerTransaction
{
    public function execute(int $organizationId, string $description, int $debitAccountId, int $creditAccountId, int $amountMinor, string $currency = 'TZS'): int
    {
        if ($amountMinor < 0) {
            throw new \InvalidArgumentException('Ledger amount must be non-negative.');
        }

        if ($debitAccountId === $creditAccountId || DB::table('ledger_accounts')
            ->where('organization_id', $organizationId)->where('currency', $currency)
            ->whereIn('id', [$debitAccountId, $creditAccountId])->count() !== 2) {
            throw new \InvalidArgumentException('Ledger accounts must be distinct and match the organization and currency.');
        }

        return DB::transaction(function () use ($organizationId, $description, $debitAccountId, $creditAccountId, $amountMinor, $currency) {
            $transactionId = DB::table('ledger_transactions')->insertGetId(['organization_id' => $organizationId, 'reference' => 'TXN-'.Str::ulid(), 'description' => $description, 'posted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            DB::table('ledger_entries')->insert([
                ['ledger_transaction_id' => $transactionId, 'ledger_account_id' => $debitAccountId, 'amount_minor' => $amountMinor, 'direction' => 'debit', 'currency' => $currency, 'created_at' => now(), 'updated_at' => now()],
                ['ledger_transaction_id' => $transactionId, 'ledger_account_id' => $creditAccountId, 'amount_minor' => $amountMinor, 'direction' => 'credit', 'currency' => $currency, 'created_at' => now(), 'updated_at' => now()],
            ]);

            return $transactionId;
        });
    }
}
