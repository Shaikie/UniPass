<?php

use App\Domain\Ledger\PilotAccounts;
use App\Domain\Ledger\PostLedgerTransaction;
use App\Domain\Ledger\VerifyLedger;
use App\Models\Organization;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('keeps balanced postings immutable and detects incomplete postings without changing them', function () {
    $org = Organization::create(['slug' => 'ledger-test', 'name' => 'Ledger test', 'type' => 'college']);
    $other = Organization::create(['slug' => 'ledger-other', 'name' => 'Other ledger', 'type' => 'college']);
    $accounts = app(PilotAccounts::class)->forOrganization($org->id, 'TZS');
    $id = app(PostLedgerTransaction::class)->execute($org->id, 'Valid', $accounts['CASH_CLEARING'], $accounts['ORGANIZER_FUNDS'], 100, 'TZS');
    expect(app(VerifyLedger::class)->violations($org->id))->toBe([]);
    expect(fn () => DB::table('ledger_entries')->where('ledger_transaction_id', $id)->update(['amount_minor' => 1]))->toThrow(QueryException::class);
    expect(fn () => DB::table('ledger_entries')->where('ledger_transaction_id', $id)->delete())->toThrow(QueryException::class);
    expect(fn () => DB::table('ledger_transactions')->where('id', $id)->update(['description' => 'Edited']))->toThrow(QueryException::class);
    $bad = DB::table('ledger_transactions')->insertGetId(['organization_id' => $org->id, 'reference' => 'fixture-incomplete-posting', 'description' => 'Incomplete', 'posted_at' => now()]);
    expect(app(VerifyLedger::class)->violations($other->id))->toBe([])
        ->and(app(VerifyLedger::class)->violations($org->id))->toBe([['transaction_id' => $bad, 'organization_id' => $org->id]]);
    $this->artisan('unipass:ledger-verify', ['--organization' => $org->slug])->assertExitCode(1);
    $this->assertDatabaseHas('ledger_transactions', ['id' => $bad, 'description' => 'Incomplete']);
});
