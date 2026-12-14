<?php

declare(strict_types=1);

use App\Domain\Ticketing\PurchaseTicket;
use App\Models\TicketCategory;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('testing') || config('unipass.payment_mode') !== 'sandbox'
    || ! config('unipass.demo_seed') || DB::getDriverName() !== 'mysql' || ! function_exists('pcntl_fork')) {
    fwrite(STDERR, "Use a disposable MySQL test database with sandbox demo mode and PCNTL enabled.\n");
    exit(2);
}

$buyers = 200;
$stock = 50;
$workers = 16;
$prefix = 'load-'.bin2hex(random_bytes(8));
$dir = sys_get_temp_dir().'/unipass-'.$prefix;
if (! mkdir($dir, 0700)) {
    exit(2);
}
$org = DB::table('organizations')->insertGetId(['name' => 'Synthetic load tenant', 'slug' => $prefix, 'type' => 'college']);
$event = DB::table('events')->insertGetId([
    'organization_id' => $org, 'title' => 'Synthetic ticket load event', 'slug' => $prefix,
    'status' => 'registration_open', 'starts_at' => now()->subHour(), 'ends_at' => now()->addHour(), 'capacity' => $stock,
]);
$categoryId = DB::table('ticket_categories')->insertGetId([
    'event_id' => $event, 'name' => 'Load test tickets', 'inventory' => $stock, 'per_order_limit' => 1,
    'price_minor' => 1000, 'currency' => 'TZS',
]);
$hash = Hash::make(bin2hex(random_bytes(20)));
$users = [];
for ($i = 0; $i < $buyers; $i++) {
    $users[] = ['name' => 'Synthetic buyer '.$i, 'email' => $prefix.'-'.$i.'@example.test', 'password' => $hash];
}
DB::table('users')->insert($users);
$ids = DB::table('users')->where('email', 'like', $prefix.'-%@example.test')->orderBy('id')->pluck('id')->all();
if (count($ids) !== $buyers) {
    throw new RuntimeException('Incorrect number of synthetic buyers.');
}
DB::table('memberships')->insert(array_map(fn ($id) => ['organization_id' => $org, 'user_id' => $id, 'status' => 'active'], $ids));

// Never share a parent database socket with the forked workers.
DB::purge();
$children = [];
for ($worker = 0; $worker < $workers; $worker++) {
    $pid = pcntl_fork();
    if ($pid === -1) {
        break;
    }
    if ($pid !== 0) {
        $children[] = $pid;

        continue;
    }
    $results = [];
    while (! is_file($dir.'/begin')) {
        usleep(5000);
        clearstatcache();
    }
    $action = app(PurchaseTicket::class);
    for ($i = $worker; $i < $buyers; $i += $workers) {
        $start = hrtime(true);
        try {
            $category = TicketCategory::query()->findOrFail($categoryId);
            $action->execute((int) $ids[$i], $category, 1, $prefix.'-'.$i);
            $status = 201;
        } catch (HttpExceptionInterface $e) {
            $status = $e->getStatusCode();
        } catch (Throwable $e) {
            $status = 500;
            fwrite(STDERR, 'Unexpected checkout exception: '.get_class($e)."\n");
        }
        $results[] = ['status' => $status, 'milliseconds' => (hrtime(true) - $start) / 1000000];
    }
    file_put_contents($dir.'/'.$worker.'.json', json_encode($results, JSON_THROW_ON_ERROR));
    DB::purge();
    exit(0);
}
touch($dir.'/begin');
$start = hrtime(true);
$success = count($children) === $workers;
foreach ($children as $child) {
    pcntl_waitpid($child, $exit);
    $success = $success && pcntl_wifexited($exit) && pcntl_wexitstatus($exit) === 0;
}
$milliseconds = (hrtime(true) - $start) / 1000000;
$results = [];
foreach (glob($dir.'/*.json') ?: [] as $file) {
    array_push($results, ...json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR));
    unlink($file);
}
unlink($dir.'/begin');
rmdir($dir);
$status = array_count_values(array_column($results, 'status'));
$latencies = array_column($results, 'milliseconds');
sort($latencies, SORT_NUMERIC);
$sold = (int) DB::table('ticket_categories')->where('id', $categoryId)->value('sold');
$issued = DB::table('tickets')->where('organization_id', $org)->where('event_id', $event)->count();
$payments = DB::table('payment_intents')->where('organization_id', $org)->where('status', 'confirmed')->count();
printf(
    "%d distinct buyers; %d workers; %d stock; %d successful; %d rejected as sold out; %d tickets; %d payments; %.0fms p95 domain time; %.1fs elapsed\n",
    $buyers, count($children), $stock, $status[201] ?? 0, $status[409] ?? 0, $issued, $payments,
    $latencies[max(0, (int) ceil(count($latencies) * 0.95) - 1)] ?? 0, $milliseconds / 1000,
);
exit($success && count($results) === $buyers && ($status[201] ?? 0) === $stock && ($status[409] ?? 0) === $buyers - $stock
    && $sold === $stock && $issued === $stock && $payments === $stock ? 0 : 1);
