<?php

declare(strict_types=1);

use App\Domain\Payments\SandboxTicketEvents;
use App\Domain\Seating\AdjacentSeats;
use App\Domain\Seating\HoldSeat;
use App\Domain\Ticketing\PurchaseTicket;
use App\Models\PaymentIntent;
use App\Models\TicketCategory;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

$driver = DB::getDriverName();
$database = DB::connection()->getDatabaseName();
$dbName = $driver === 'sqlite' ? basename($database) : $database;
if (! $app->environment('testing') || ! in_array($driver, ['mysql', 'sqlite'], true)
    || ! in_array($dbName, ['unipass_upgrade_test', 'unipass_upgrade_test.sqlite'], true)) {
    fwrite(STDERR, "Use a freshly created, disposable unipass_upgrade_test database.\n");
    exit(2);
}
if (Schema::getTableListing() !== []) {
    throw new RuntimeException('The upgrade rehearsal requires an empty database.');
}

$migrate = function (array $paths = []) use ($kernel): void {
    $options = $paths ? ['--path' => $paths] : [];
    $status = $kernel->call('migrate', ['--force' => true] + $options);
    echo $kernel->output();
    if ($status !== 0) {
        throw new RuntimeException('Migration failed.');
    }
};

// The eight original migration files at main b68ab1f. Do not seed current
// models into the old schema: fixtures describe records the old schema stored.
$baseline = [
    '2026_12_07_000001_create_foundation',
    '2026_12_07_000002_protect_audit_logs',
    '2026_12_07_000003_create_authorization_tables',
    '2026_12_07_000004_create_platform_domains',
    '2026_12_07_000005_create_later_phase_domains',
    '2026_12_08_000006_create_notifications',
    '2026_12_08_000007_create_event_seating',
    '2026_12_08_000008_create_student_verifications',
];
$migrate(array_map(fn (string $file) => 'database/migrations/'.$file.'.php', $baseline));

$org = DB::table('organizations')->insertGetId(['name' => 'Synthetic legacy college', 'slug' => 'legacy-college', 'type' => 'college']);
$user = DB::table('users')->insertGetId(['name' => 'Synthetic student', 'email' => 'upgrade@example.test', 'password' => password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT)]);
DB::table('memberships')->insert(['organization_id' => $org, 'user_id' => $user, 'status' => 'active']);
$event = DB::table('events')->insertGetId(['organization_id' => $org, 'title' => 'Synthetic legacy event', 'slug' => 'legacy-event', 'starts_at' => now()->subDay(), 'ends_at' => now()->addDay()]);
$category = DB::table('ticket_categories')->insertGetId(['event_id' => $event, 'name' => 'Regular', 'inventory' => 10, 'sold' => 1, 'price_minor' => 2500]);
$order = DB::table('orders')->insertGetId(['organization_id' => $org, 'user_id' => $user, 'event_id' => $event, 'public_id' => 'legacy-order', 'subtotal_minor' => 2500, 'total_minor' => 2500, 'status' => 'paid']);
DB::table('order_items')->insert(['order_id' => $order, 'ticket_category_id' => $category, 'quantity' => 1, 'unit_price_minor' => 2500, 'total_minor' => 2500]);
DB::table('tickets')->insert(['organization_id' => $org, 'user_id' => $user, 'event_id' => $event, 'order_id' => $order, 'public_id' => 'legacy-ticket', 'secret_hash' => hash('sha256', 'synthetic')]);
DB::table('payment_intents')->insert(['organization_id' => $org, 'order_id' => $order, 'idempotency_key' => 'legacy-intent', 'provider_reference' => 'legacy-payment', 'status' => 'confirmed', 'amount_minor' => 2500, 'net_minor' => 2500]);
DB::table('student_verifications')->insert(['user_id' => $user, 'institution' => 'Legacy unverified organization name', 'student_number' => 'FIXTURE-001']);
DB::table('audit_logs')->insert(['organization_id' => $org, 'actor_id' => $user, 'action' => 'legacy.ticket.purchased', 'entity_type' => 'order', 'entity_id' => (string) $order]);

$legacyApprover = DB::table('users')->insertGetId(['name' => 'Synthetic legacy approver', 'email' => 'legacy-approver@example.test', 'password' => password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT)]);
$legacyExpense = DB::table('expenses')->insertGetId(['organization_id' => $org, 'created_by' => $user, 'description' => 'Legacy rental', 'amount_minor' => 700, 'status' => 'approved']);
$legacyApproval = DB::table('expense_approvals')->insertGetId(['expense_id' => $legacyExpense, 'approver_id' => $legacyApprover, 'decision' => 'approved', 'decided_at' => now()]);

$legacyFields = [
    'organizations' => ['id', 'name', 'slug'],
    'users' => ['id', 'email', 'password'],
    'memberships' => ['organization_id', 'user_id', 'status'],
    'events' => ['id', 'organization_id', 'slug', 'starts_at', 'ends_at'],
    'ticket_categories' => ['id', 'event_id', 'inventory', 'sold', 'price_minor'],
    'orders' => ['id', 'public_id', 'organization_id', 'event_id', 'user_id', 'total_minor', 'status'],
    'order_items' => ['id', 'order_id', 'ticket_category_id', 'quantity', 'total_minor'],
    'tickets' => ['id', 'public_id', 'organization_id', 'event_id', 'order_id', 'user_id', 'secret_hash', 'status'],
    'payment_intents' => ['id', 'order_id', 'organization_id', 'provider_reference', 'status', 'amount_minor', 'net_minor'],
    'student_verifications' => ['id', 'user_id', 'institution', 'student_number', 'status'],
    'audit_logs' => ['id', 'organization_id', 'actor_id', 'action', 'entity_id', 'created_at'],
];
$snapshot = function () use ($legacyFields, $user): array {
    $rows = [];
    foreach ($legacyFields as $table => $fields) {
        $query = DB::table($table)->when($table === 'users', fn ($q) => $q->where('id', $user));
        $rows[$table] = (array) (clone $query)->select($fields)->first();
        if (count($rows[$table]) !== count($fields) || $query->count() !== 1) {
            throw new RuntimeException('Unexpected row count or missing legacy fields: '.$table);
        }
    }

    return $rows;
};
$before = $snapshot();
$adjacentMigration = 'database/migrations/2026_12_16_090001_add_adjacent_seat_groups.php';
$beforeAdjacent = array_values(array_filter(array_map(
    fn (string $file) => 'database/migrations/'.basename($file),
    glob(dirname(__DIR__, 2).'/database/migrations/*.php')
), fn (string $file) => $file < $adjacentMigration));
$migrate($beforeAdjacent);
if ($snapshot() !== $before
    || DB::table('student_verifications')->whereNull('organization_id')->count() !== 1
    || DB::table('payment_intents')->where('status', 'confirmed')->whereNull('expires_at')->count() !== 1
    || ! Schema::hasTable('fee_rules')) {
    throw new RuntimeException('Upgrade changed historical records, mis-scoped a legacy verification or did not reach the release schema.');
}
// Create a checkout using the old single-seat storage shape before applying
// the adjacent-seat migration. Keep the historical snapshot checks above separate.
$secret = bin2hex(random_bytes(32));
config(['unipass.payment_mode' => 'sandbox', 'unipass.sandbox_async_tickets' => true, 'unipass.sandbox_webhook_secret' => $secret]);
$assignedEvent = DB::table('events')->insertGetId([
    'organization_id' => $org, 'title' => 'Synthetic legacy seat checkout', 'slug' => 'legacy-seat',
    'status' => 'registration_open', 'visibility' => 'public', 'starts_at' => now(), 'ends_at' => now()->addDay(),
]);
$assignedCategory = TicketCategory::create([
    'event_id' => $assignedEvent, 'name' => 'Reserved seat', 'inventory' => 2, 'per_order_limit' => 2, 'price_minor' => 1500, 'currency' => 'TZS',
])->refresh();
$layout = DB::table('venue_layouts')->insertGetId(['organization_id' => $org, 'name' => 'Legacy room', 'venue' => 'Fixture', 'layout' => '[]']);
foreach (['A1', 'A2'] as $label) {
    $seat = DB::table('seats')->insertGetId(['venue_layout_id' => $layout, 'label' => $label]);
    DB::table('event_seats')->insert(['event_id' => $assignedEvent, 'seat_id' => $seat]);
}
$hold = app(HoldSeat::class)->execute($assignedEvent, $seat, $user);
$checkout = app(PurchaseTicket::class)->execute($user, $assignedCategory, 1, 'legacy-seat-checkout', seatKey: $hold->hold_key);
$payment = PaymentIntent::query()->where('order_id', $checkout->id)->sole();
$metadata = $payment->metadata;
if ($checkout->status !== 'pending' || ($metadata['seat_hold_ids'] ?? []) !== [$hold->id]) {
    throw new RuntimeException('Could not stage the legacy pending checkout.');
}
unset($metadata['seat_hold_ids']);
$metadata['seat_hold_id'] = $hold->id;
$payment->update(['metadata' => $metadata]);

$migrate();
$registration = DB::table('student_verifications')->where('user_id', $user)->value('student_number');
if (! is_string($registration) || $registration === 'FIXTURE-001' || Crypt::decryptString($registration) !== 'FIXTURE-001') {
    throw new RuntimeException('Student registration evidence was not preserved as ciphertext.');
}
if (! DB::table('expenses')->where(['id' => $legacyExpense, 'created_by' => $user, 'amount_minor' => 700, 'status' => 'approved', 'required_approvals' => 1])->exists()
    || ! DB::table('expense_approvals')->where(['id' => $legacyApproval, 'approver_id' => $legacyApprover, 'decision' => 'approved', 'stage' => 1])->exists()) {
    throw new RuntimeException('The expense approval upgrade did not preserve the legacy approval.');
}
if (DB::table('seats')->where('venue_layout_id', $layout)->whereNull('row_code')->whereNull('row_position')->count() !== 2
    || app(AdjacentSeats::class)->find($assignedEvent, 2, false) !== []
    || count(app(AdjacentSeats::class)->find($assignedEvent, 1, true)) !== 1
    || $payment->refresh()->metadata !== $metadata) {
    throw new RuntimeException('Migration changed the old layout or pending checkout metadata.');
}
$timestamp = now()->getTimestamp();
$body = json_encode([
    'id' => 'legacy-seat-confirmation', 'type' => 'payment.confirmed', 'reference' => $payment->provider_reference,
    'amount_minor' => $payment->amount_minor, 'currency' => $payment->currency,
], JSON_THROW_ON_ERROR);
$signature = hash_hmac('sha256', $timestamp.'.'.$body, $secret);
$gateway = app(SandboxTicketEvents::class);
if ($gateway->receive($body, $signature, $timestamp) !== 'confirmed'
    || $gateway->receive($body, $signature, $timestamp) !== 'duplicate'
    || $checkout->refresh()->status !== 'paid' || $checkout->tickets()->count() !== 1
    || DB::table('event_seats')->where('id', $hold->event_seat_id)->value('status') !== 'booked'
    || $hold->refresh()->status !== 'consumed') {
    throw new RuntimeException('Legacy pending payment did not book its original seat exactly once after upgrade.');
}
$migrationCount = DB::table('migrations')->count();
$migrate();
if (DB::table('migrations')->count() !== $migrationCount || $checkout->tickets()->count() !== 1
    || DB::table('student_verifications')->where('user_id', $user)->value('student_number') !== $registration) {
    throw new RuntimeException('A repeated migration changed the upgraded database.');
}

echo "Verified legacy relationships, unstructured layouts, scalar pending seat confirmation, and a no-op repeat migration.\n";
