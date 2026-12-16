<?php

declare(strict_types=1);

use App\Domain\Payments\SandboxTicketEvents;
use App\Domain\Seating\HoldSeat;
use App\Domain\Ticketing\PurchaseTicket;
use App\Domain\Ticketing\TicketWaitlist;
use App\Models\Order;
use App\Models\PaymentIntent;
use App\Models\TicketCategory;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\HttpKernel\Exception\HttpException;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('testing') || config('unipass.payment_mode') !== 'sandbox'
    || ! config('unipass.demo_seed') || DB::getDriverName() !== 'mysql' || ! function_exists('pcntl_fork')) {
    fwrite(STDERR, "Use a disposable MySQL test database with sandbox demo mode and PCNTL enabled.\n");
    exit(2);
}

$prefix = 'async-race-'.bin2hex(random_bytes(8));
$secret = bin2hex(random_bytes(32));
config(['unipass.sandbox_async_tickets' => true, 'unipass.sandbox_webhook_secret' => $secret]);
$org = DB::table('organizations')->insertGetId(['name' => 'Synthetic async race tenant', 'slug' => $prefix, 'type' => 'college']);
$event = DB::table('events')->insertGetId([
    'organization_id' => $org, 'title' => 'Callback race', 'slug' => $prefix,
    'status' => 'registration_open', 'starts_at' => now()->subHour(), 'ends_at' => now()->addHour(),
]);
$buyer = DB::table('users')->insertGetId(['name' => 'Synthetic async buyer', 'email' => $prefix.'@example.test', 'password' => Hash::make(bin2hex(random_bytes(32)))]);

$newCheckout = function (string $key) use ($event, $buyer): array {
    $category = TicketCategory::create([
        'event_id' => $event, 'name' => $key, 'inventory' => 1, 'per_order_limit' => 1, 'price_minor' => 1000, 'currency' => 'TZS',
    ])->refresh();
    $order = app(PurchaseTicket::class)->execute($buyer, $category, 1, $key);
    if ($order->status !== 'pending') {
        throw new RuntimeException('Async fixture did not create a pending order.');
    }
    $payment = PaymentIntent::query()->where('order_id', $order->id)->firstOrFail();

    return [$order, $payment, $category];
};

$race = function (array $tasks) use ($prefix): array {
    $dir = sys_get_temp_dir().'/unipass-'.$prefix.'-'.bin2hex(random_bytes(4));
    if (! mkdir($dir, 0700)) {
        throw new RuntimeException('Could not create worker barrier.');
    }
    DB::purge();
    $workers = [];
    try {
        foreach ($tasks as $i => $task) {
            $pid = pcntl_fork();
            if ($pid === -1) {
                throw new RuntimeException('Could not fork a callback worker.');
            }
            if ($pid !== 0) {
                $workers[$i] = $pid;

                continue;
            }
            try {
                $until = microtime(true) + 15;
                while (! is_file($dir.'/go')) {
                    if (microtime(true) > $until) {
                        throw new RuntimeException('Worker barrier timed out.');
                    }
                    usleep(1000);
                    clearstatcache();
                }
                file_put_contents($dir.'/'.$i, json_encode($task(), JSON_THROW_ON_ERROR));
                exit(0);
            } catch (Throwable $e) {
                fwrite(STDERR, get_class($e).': '.$e->getMessage()."\n");
                exit(1);
            }
        }
        touch($dir.'/go');
        $results = [];
        foreach ($workers as $i => $pid) {
            pcntl_waitpid($pid, $status);
            unset($workers[$i]);
            if (! pcntl_wifexited($status) || pcntl_wexitstatus($status) !== 0) {
                throw new RuntimeException("Worker $i failed.");
            }
            $results[$i] = json_decode(file_get_contents($dir.'/'.$i), true, 512, JSON_THROW_ON_ERROR);
        }

        return $results;
    } finally {
        touch($dir.'/go');
        foreach ($workers as $pid) {
            pcntl_waitpid($pid, $status);
        }
        foreach (glob($dir.'/*') as $file) {
            unlink($file);
        }
        rmdir($dir);
    }
};

$callback = function (PaymentIntent $payment, string $id) use ($secret): string {
    $body = json_encode([
        'id' => $id, 'type' => 'payment.confirmed', 'reference' => $payment->provider_reference,
        'amount_minor' => $payment->amount_minor, 'currency' => $payment->currency,
    ], JSON_THROW_ON_ERROR);
    $time = now()->getTimestamp();

    return app(SandboxTicketEvents::class)->receive($body, hash_hmac('sha256', $time.'.'.$body, $secret), $time);
};

$verify = function (Order $order, PaymentIntent $payment, TicketCategory $category, string $status, int $count, string $holdStatus): void {
    $ledger = DB::table('ledger_transactions')->where('organization_id', $order->organization_id)
        ->whereIn('description', ['Ticket payment '.$order->public_id, 'Platform fee '.$order->public_id])->count();
    if ($order->refresh()->status !== ($status === 'confirmed' ? 'paid' : $status)
        || $payment->refresh()->status !== $status || $category->refresh()->sold !== $count
        || $order->tickets()->count() !== $count || $ledger !== $count * 2
        || DB::table('reservations')->where('id', $payment->metadata['allocation_id'])->value('status') !== $holdStatus
        || DB::table('payment_events')->where('payment_intent_id', $payment->id)->count() !== 1) {
        throw new RuntimeException('The race left inconsistent payment, order, inventory, allocation or ledger state.');
    }
};

[$order, $payment, $category] = $newCheckout('Duplicate webhook');
$deliver = fn () => $callback($payment, $prefix.'-duplicate');
$results = array_count_values($race(array_fill(0, 8, $deliver)));
if (($results['confirmed'] ?? 0) !== 1 || ($results['duplicate'] ?? 0) !== 7) {
    throw new RuntimeException('Expected one confirmation and seven idempotent duplicate deliveries.');
}
$verify($order, $payment, $category, 'confirmed', 1, 'consumed');

[$order, $payment, $category] = $newCheckout('Expiry race');
$expiry = $payment->expires_at->getTimestamp();
[$callbackResult, $expiredCount] = $race([
    function () use ($callback, $payment, $expiry, $prefix) {
        Carbon::setTestNow(Carbon::createFromTimestamp($expiry - 1));

        return $callback($payment, $prefix.'-deadline');
    },
    function () use ($expiry) {
        Carbon::setTestNow(Carbon::createFromTimestamp($expiry + 1));

        return app(SandboxTicketEvents::class)->expire();
    },
]);
if ($callbackResult === 'confirmed' && $expiredCount === 0) {
    $verify($order, $payment, $category, 'confirmed', 1, 'consumed');
} elseif ($callbackResult === 'review_required' && $expiredCount === 1) {
    $verify($order, $payment, $category, 'review_required', 0, 'expired');
} else {
    throw new RuntimeException('Unexpected race outcome at allocation expiry.');
}
echo "MySQL async acceptance passed: one issue across eight concurrent deliveries; consistent cutoff winner ($callbackResult).\n";

// Exactly one row of three seats. A second group and a direct buyer must
// not take any part of the first group's row, regardless of lock order.
$event = DB::table('events')->insertGetId([
    'organization_id' => $org, 'title' => 'Synthetic adjacent seat race', 'slug' => $prefix.'-seats',
    'status' => 'registration_open', 'visibility' => 'public', 'starts_at' => now()->subHour(), 'ends_at' => now()->addHour(),
]);
$layout = DB::table('venue_layouts')->insertGetId(['organization_id' => $org, 'name' => 'Fixture', 'venue' => 'Fixture', 'layout' => '[]']);
$seats = [];
for ($i = 1; $i <= 3; $i++) {
    $seats[] = DB::table('seats')->insertGetId(['venue_layout_id' => $layout, 'label' => "A$i", 'row_code' => 'A', 'row_position' => $i]);
    DB::table('event_seats')->insert(['event_id' => $event, 'seat_id' => end($seats)]);
}
$later = DB::table('users')->insertGetId(['name' => 'Synthetic later buyer', 'email' => $prefix.'-later@example.test', 'password' => Hash::make(bin2hex(random_bytes(32)))]);
DB::table('memberships')->insert([
    ['organization_id' => $org, 'user_id' => $buyer, 'status' => 'active'],
    ['organization_id' => $org, 'user_id' => $later, 'status' => 'active'],
]);
$category = TicketCategory::create([
    'event_id' => $event, 'name' => 'Adjacent queue', 'inventory' => 3, 'per_order_limit' => 3, 'price_minor' => 1000, 'currency' => 'TZS',
])->refresh();
app(TicketWaitlist::class)->execute($buyer, $category, 'join', 3);
app(TicketWaitlist::class)->execute($later, $category, 'join', 2);
$outcome = function (callable $task): string {
    try {
        $task();

        return 'success';
    } catch (HttpException $e) {
        if ($e->getStatusCode() !== 409) {
            throw $e;
        }

        return 'conflict';
    }
};
$results = $race([
    fn () => $outcome(fn () => app(TicketWaitlist::class)->execute($buyer, $category, 'claim')),
    fn () => $outcome(fn () => app(TicketWaitlist::class)->execute($later, $category, 'claim')),
    fn () => $outcome(fn () => app(HoldSeat::class)->execute($event, $seats[1], $later)),
]);
ksort($results);
$allocation = DB::table('reservations')->where('event_id', $event)->sole();
$holds = DB::table('seat_holds')->where('event_id', $event)->get();
if ($results !== ['success', 'conflict', 'conflict'] || (int) $allocation->user_id !== $buyer || (int) $allocation->quantity !== 3
    || $allocation->status !== 'held' || $holds->count() !== 3 || $holds->pluck('event_seat_id')->unique()->count() !== 3
    || $holds->contains(fn ($hold) => $hold->status !== 'held'
        || (int) $hold->user_id !== $buyer || (int) $hold->reservation_id !== (int) $allocation->id)
    || DB::table('ticket_waitlist')->where(['ticket_category_id' => $category->id, 'user_id' => $later])->value('status') !== 'queued') {
    throw new RuntimeException('The first group did not retain its entire row under contention.');
}
echo "MySQL adjacent-seat acceptance passed: one full FIFO group allocated, competing claim and direct hold rejected.\n";
