<?php

declare(strict_types=1);

use App\Domain\Audit\AuditRecorder;
use App\Domain\Checkin\TicketToken;
use App\Domain\Ticketing\PurchaseTicket;
use App\Models\TicketCategory;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$mode = $argv[1] ?? '';
$file = $argv[2] ?? '';
$side = ['seed' => 'src', 'verify' => 'dst'][$mode] ?? null;
if (! $app->environment('testing') || getenv('UNIPASS_DISPOSABLE_MYSQL_REHEARSAL') !== '1' || ! $side || ! $file
    || DB::getDriverName() !== 'mysql' || ! preg_match('/^unipass_rehearsal_'.$side.'_[0-9]+_[0-9]+$/D', DB::connection()->getDatabaseName())) {
    fwrite(STDERR, "This fixture is only for the disposable MySQL CI rehearsal.\n");
    exit(2);
}

$org = (int) DB::table('organizations')->where('slug', 'coict')->sole()->id;
if ($mode === 'seed') {
    $buyer = (int) DB::table('users')->where('email', 'demo@unipass.test')->sole()->id;
    $category = TicketCategory::query()->whereHas('event', fn ($query) => $query->where('organization_id', $org))
        ->where('name', 'Regular')->sole();
    $order = app(PurchaseTicket::class)->execute($buyer, $category, 1, 'backup-rehearsal-checkout');
    if ($order->status !== 'paid') {
        throw new RuntimeException('Backup rehearsal needs a completed checkout.');
    }
    app(AuditRecorder::class)->record('backup.rehearsal', 'order', $order->id, null, ['status' => 'paid'], $org);
}

$marker = DB::table('audit_logs')->where(['organization_id' => $org, 'action' => 'backup.rehearsal'])->sole();
$order = DB::table('orders')->where(['organization_id' => $org, 'id' => $marker->entity_id, 'status' => 'paid'])->sole();
$ticket = DB::table('tickets')->where(['organization_id' => $org, 'order_id' => $order->id, 'status' => 'valid'])->sole();
$payment = DB::table('payment_intents')->where(['organization_id' => $org, 'order_id' => $order->id, 'status' => 'confirmed'])->sole();
$entries = DB::table('ledger_entries as e')->join('ledger_transactions as t', 't.id', '=', 'e.ledger_transaction_id')
    ->where('t.organization_id', $org)->whereIn('t.description', ['Ticket payment '.$order->public_id, 'Platform fee '.$order->public_id])
    ->orderBy('e.id')->get(['e.*'])->all();
if (count($entries) !== 4 || ! hash_equals($ticket->secret_hash, hash('sha256', app(TicketToken::class)->issue($ticket->public_id)))) {
    throw new RuntimeException('Recovered financial entries or wallet token are not valid.');
}
$fingerprint = hash('sha256', json_encode([$marker, $order, $ticket, $payment, $entries], JSON_THROW_ON_ERROR));
if ($mode === 'seed') {
    file_put_contents($file, $fingerprint);
    exit(0);
}
if (! hash_equals(trim(file_get_contents($file)), $fingerprint)) {
    throw new RuntimeException('Restored checkout differs from source snapshot.');
}
foreach (['ledger_entries' => $entries[0]->id, 'audit_logs' => $marker->id] as $table => $id) {
    $blocked = false;
    DB::beginTransaction();
    try {
        DB::table($table)->where('id', $id)->update(['id' => $id]);
    } catch (QueryException $exception) {
        $blocked = (string) $exception->getCode() === '45000';
    } finally {
        DB::rollBack();
    }
    if (! $blocked) {
        throw new RuntimeException('Recovered append-only trigger is missing on '.$table.'.');
    }
}
echo "Restored checkout, valid wallet token, payment, ledger and audit with append-only triggers intact.\n";
