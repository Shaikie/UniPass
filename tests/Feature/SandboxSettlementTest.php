<?php

use App\Domain\Organizations\PilotRoles;
use App\Models\Event;
use App\Models\Organization;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('posts only a matched, closed sandbox checkout period with independent approval', function (int $fee) {
    config(['unipass.demo_seed' => true, 'unipass.payment_mode' => 'sandbox']);
    $this->seed(DatabaseSeeder::class);
    $student = User::where('email', 'demo@unipass.test')->firstOrFail();
    $finance = User::where('email', 'finance@unipass.test')->firstOrFail();
    $approver = User::where('email', 'approver@unipass.test')->firstOrFail();
    $event = Event::where('slug', 'coict-innovation-week')->firstOrFail();
    $org = (int) $event->organization_id;
    $other = (int) Organization::where('slug', 'udsm')->value('id');
    $category = $event->ticketCategories()->firstOrFail();
    $order = $this->actingAs($student)->postJson("/api/ticket-categories/$category->id/purchase", ['quantity' => 1], [
        'Idempotency-Key' => 'rehearsal-settlement-charge',
    ])->assertCreated()->json('id');
    $payment = DB::table('payment_intents')->where('order_id', $order)->first();
    $day = now('Africa/Dar_es_Salaam')->toDateString();
    $base = "/workspaces/$org/sandbox-settlements";
    $statement = fn ($total, $cost = 0) => "kind,reference,amount_minor,currency,provider_fee_minor\ncharge,$payment->provider_reference,$total,TZS,$cost\n";
    $draft = ['reference' => 'SBX-CLOSED-01', 'from' => $day, 'to' => $day, 'statement' => $statement($payment->amount_minor, $fee)];
    $net = (int) $payment->amount_minor - $fee;
    $this->postJson($base, $draft)->assertForbidden();
    $this->actingAs($finance)->postJson($base, $draft)->assertUnprocessable();
    PilotRoles::grant($org, $finance->id, 'finance-approver');
    $this->travel(1)->days();
    try {
        $this->postJson($base, [...$draft, 'statement' => $statement(1)])->assertUnprocessable();
        DB::table('payment_intents')->where('id', $payment->id)->update(['provider_cost_minor' => 50]);
        $this->postJson($base, [...$draft, 'statement' => $statement($payment->amount_minor, 50)])->assertUnprocessable();
        DB::table('payment_intents')->where('id', $payment->id)->update(['provider_cost_minor' => 0]);
        $settlement = $this->postJson($base, $draft)->assertCreated()
            ->assertJsonPath('amount_minor', $net)->assertJsonPath('provider_fee_minor', $fee)->json('id');
        $this->postJson($base, $draft)->assertCreated()->assertJsonPath('id', $settlement);
        $this->postJson($base, [...$draft, 'statement' => $statement($payment->amount_minor, $fee + 1)])->assertConflict();
        $this->postJson($base, [...$draft, 'statement' => $statement($payment->amount_minor, $payment->amount_minor)])->assertUnprocessable();
        $this->postJson($base, [...$draft, 'reference' => 'SBX-OVERLAP'])->assertConflict();
        $this->postJson("$base/$settlement/decision", ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($approver)->postJson("/workspaces/$other/sandbox-settlements/$settlement/decision", ['decision' => 'approve'])->assertForbidden();
        DB::table('payment_intents')->where('id', $payment->id)->update(['provider_reference' => 'SBX-HISTORICAL-CORRECTION']);
        $this->postJson("$base/$settlement/decision", ['decision' => 'approve'])->assertConflict();
        DB::table('payment_intents')->where('id', $payment->id)->update(['provider_reference' => $payment->provider_reference]);
        $result = $this->postJson("$base/$settlement/decision", ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'posted');
        $ledgerId = $result->json('ledger_transaction_id');
        $this->postJson("$base/$settlement/decision", ['decision' => 'approve'])->assertOk()->assertJsonPath('ledger_transaction_id', $ledgerId)->assertJsonPath('provider_fee_transaction_id', $result->json('provider_fee_transaction_id'));
        $this->postJson("$base/$settlement/decision", ['decision' => 'reject'])->assertConflict();
        $entries = DB::table('ledger_entries as e')->join('ledger_accounts as a', 'a.id', '=', 'e.ledger_account_id')
            ->where('e.ledger_transaction_id', $ledgerId)->orderBy('e.direction')->get(['a.code', 'e.direction', 'e.amount_minor']);
        expect($entries)->toHaveCount(2)
            ->and($entries[0]->code)->toBe('CASH_CLEARING')->and($entries[0]->direction)->toBe('credit')
            ->and($entries[1]->code)->toBe('SANDBOX_SETTLED_CASH')->and($entries[1]->direction)->toBe('debit')
            ->and((int) $entries[0]->amount_minor)->toBe($net)
            ->and((int) $entries[1]->amount_minor)->toBe($net);
        expect(DB::table('ledger_transactions')->where('description', "Sandbox checkout settlement $settlement")->count())->toBe(1);
        $feeId = $result->json('provider_fee_transaction_id');
        if ($fee > 0) {
            $feeEntries = DB::table('ledger_entries as e')->join('ledger_accounts as a', 'a.id', '=', 'e.ledger_account_id')
                ->where('e.ledger_transaction_id', $feeId)->orderBy('e.direction')->get(['a.code', 'a.type', 'e.direction', 'e.amount_minor']);
            expect($feeId)->not->toBeNull()
                ->and($feeEntries)->toHaveCount(2)
                ->and($feeEntries[0]->code)->toBe('CASH_CLEARING')
                ->and($feeEntries[0]->direction)->toBe('credit')
                ->and($feeEntries[1]->code)->toBe('SANDBOX_PROVIDER_FEE_EXPENSE')
                ->and($feeEntries[1]->type)->toBe('expense')
                ->and($feeEntries[1]->direction)->toBe('debit')
                ->and((int) $feeEntries[0]->amount_minor)->toBe($fee)
                ->and((int) $feeEntries[1]->amount_minor)->toBe($fee);
            expect(DB::table('ledger_transactions')->where('description', "Sandbox checkout provider fees $settlement")->count())->toBe(1);
        } else {
            expect($feeId)->toBeNull();
        }
        expect((int) DB::table('payment_intents')->where('id', $payment->id)->value('provider_cost_minor'))->toBe(0);
        config(['unipass.payment_mode' => 'disabled']);
        $this->postJson("$base/$settlement/decision", ['decision' => 'approve'])->assertNotFound();
    } finally {
        $this->travelBack();
    }
})->with(['legacy zero fee' => 0, 'synthetic charge fee' => 250]);
