<?php

use App\Domain\Payments\ReconcileStatement;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('compares signed-provider-normalized records by tenant, date, exact amount and recorded fee without writes', function () {
    $a = Organization::create(['name' => 'Settlement tenant', 'slug' => 'settlement-tenant', 'type' => 'college']);
    $b = Organization::create(['name' => 'Other tenant', 'slug' => 'unrelated', 'type' => 'college']);
    $payment = fn (int $org, string $ref, string $at) => DB::table('payment_intents')->insertGetId([
        'organization_id' => $org, 'provider' => 'sandbox', 'status' => 'confirmed', 'provider_reference' => $ref,
        'idempotency_key' => $ref, 'amount_minor' => 1200, 'currency' => 'TZS', 'provider_cost_minor' => 10,
        'net_minor' => 1190, 'confirmed_at' => $at,
    ]);
    $first = $payment($a->id, 'statement-first', '2026-12-14 21:00:00');
    $other = $payment($b->id, 'statement-other', '2026-12-15 00:00:00');
    $payment($a->id, 'statement-outside', '2026-12-15 21:00:00');
    DB::table('payment_intents')->where('id', $first)->update([
        'status' => 'refunded', 'metadata' => json_encode(['refund_reference' => 'statement-refund']),
    ]);
    DB::table('refunds')->insert(['organization_id' => $a->id, 'payment_intent_id' => $first, 'amount_minor' => 1200,
        'currency' => 'TZS', 'status' => 'completed', 'decided_at' => '2026-12-15 10:30:00']);
    $file = tempnam(sys_get_temp_dir(), 'unipass-statement-');
    try {
        $head = implode(',', ReconcileStatement::HEADER)."\n";
        $run = fn (string $from = '2026-12-15') => $this->artisan('unipass:reconcile-statement', [
            'organization' => $a->slug, 'provider' => 'sandbox', 'from' => $from, 'to' => '2026-12-15', 'statement' => $file,
        ]);
        file_put_contents($file, $head."charge,statement-first,1200,TZS,10\nrefund,statement-refund,1200,TZS,0\n");
        $run()->expectsOutput('2 matched / 2 local entries / 2 statement rows.')->assertSuccessful();
        $run('2026-02-30')->assertExitCode(2);
        file_put_contents($file, $head."charge,statement-first,1200,TZS,0\ncharge,statement-first,1200,TZS,10\ncharge,statement-other,1200,TZS,10\n");
        $stream = fopen($file, 'rb');
        $report = app(ReconcileStatement::class)->compare($a->id, 'sandbox', '2026-12-15', '2026-12-15', $stream);
        fclose($stream);
        expect(array_column($report['issues'], 'issue'))->toBe([
            'amount_currency_or_fee_mismatch', 'duplicate_statement_entry', 'missing_local_entry', 'missing_statement_entry',
        ])->and(array_filter(array_column($report['issues'], 'payment')))->not->toContain($other);
        $run()->assertExitCode(1);
        file_put_contents($file, $head."charge,statement-first,1200.00,TZS,10\n");
        $run()->assertExitCode(2);
        $this->assertDatabaseCount('settlements', 0);
        $this->assertDatabaseCount('ledger_transactions', 0);
        $this->assertDatabaseHas('payment_intents', ['id' => $first, 'status' => 'refunded']);
    } finally {
        unlink($file);
    }
});

it('includes only settled sandbox institution invoices in the correct tenant', function () {
    $tenant = Organization::create(['name' => 'Billing tenant', 'slug' => 'billing-tenant', 'type' => 'university']);
    $other = Organization::create(['name' => 'Other billing tenant', 'slug' => 'other-billing-tenant', 'type' => 'university']);
    $operator = User::create(['name' => 'Fixture clerk', 'email' => 'fixture-clerk@example.test', 'password' => 'synthetic-password']);
    foreach ([[$tenant->id, 'sandbox_settled', 'invoice-settled'], [$tenant->id, 'pending', null], [$other->id, 'sandbox_settled', 'another-tenant-invoice']] as [$org, $status, $reference]) {
        DB::table('institution_plan_invoices')->insert([
            'organization_id' => $org, 'plan_code' => 'fixture', 'requested_by' => $operator->id, 'status' => $status,
            'amount_minor' => 1800, 'currency' => 'TZS', 'sandbox_reference' => $reference,
            'settled_at' => $reference ? '2026-12-15 10:30:00' : null,
        ]);
    }
    $stream = fopen('php://temp', 'w+');
    fwrite($stream, implode(',', ReconcileStatement::HEADER)."\ncharge,invoice-settled,1800,TZS,0\n");
    rewind($stream);
    expect(app(ReconcileStatement::class)->compare($tenant->id, 'sandbox', '2026-12-15', '2026-12-15', $stream))
        ->toBe(['rows' => 1, 'expected' => 1, 'matched' => 1, 'issues' => []]);
    fclose($stream);
});
