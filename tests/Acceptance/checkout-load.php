<?php

declare(strict_types=1);

use App\Domain\Ticketing\PurchaseTicket;
use App\Models\TicketCategory;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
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

$overHttp = in_array('--http', $argv, true);
if ($overHttp && (getenv('UNIPASS_DISPOSABLE_HTTP_LOAD') !== '1' || config('session.driver') !== 'database')) {
    fwrite(STDERR, "HTTP mode requires disposable test opt-in and database sessions.\n");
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
$password = bin2hex(random_bytes(20));
$hash = Hash::make($password);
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

// The fixture cannot send traffic to a live or caller-supplied host.
$openClient = function (int $i) use ($prefix, $password): array {
    $jar = new CookieJar;
    $client = new Client([
        'base_uri' => 'http://127.0.0.1:8094',
        'cookies' => $jar,
        'allow_redirects' => false,
        'http_errors' => false,
        'timeout' => 15,
    ]);
    $get = $client->get('/login');
    $initial = $jar->getCookieByName('XSRF-TOKEN')?->getValue();
    if ($get->getStatusCode() !== 200 || ! $initial) {
        throw new RuntimeException('Fixture could not open a login session.');
    }
    $login = $client->post('/login', [
        'headers' => ['X-XSRF-TOKEN' => rawurldecode($initial)],
        'form_params' => ['email' => $prefix.'-'.$i.'@example.test', 'password' => $password],
    ]);
    $fresh = $jar->getCookieByName('XSRF-TOKEN')?->getValue();
    if ($login->getStatusCode() !== 302 || ! str_ends_with($login->getHeaderLine('Location'), '/dashboard') || ! $fresh) {
        throw new RuntimeException('Fixture login did not establish an authenticated session.');
    }

    return [$client, rawurldecode($fresh)];
};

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
    $clients = [];
    try {
        if ($overHttp) {
            for ($i = $worker; $i < $buyers; $i += $workers) {
                $clients[$i] = $openClient($i);
            }
        }
        touch($dir.'/'.$worker.'.ready');
    } catch (Throwable $e) {
        fwrite(STDERR, $e->getMessage()."\n");
        touch($dir.'/'.$worker.'.failed');
        exit(1);
    }
    while (! is_file($dir.'/begin')) {
        usleep(5000);
        clearstatcache();
    }
    $action = app(PurchaseTicket::class);
    for ($i = $worker; $i < $buyers; $i += $workers) {
        $start = hrtime(true);
        try {
            if ($overHttp) {
                [$client, $csrf] = $clients[$i];
                $response = $client->post('/api/ticket-categories/'.$categoryId.'/purchase', [
                    'headers' => ['Accept' => 'application/json', 'X-XSRF-TOKEN' => $csrf, 'Idempotency-Key' => $prefix.'-'.$i],
                    'json' => ['quantity' => 1],
                ]);
                $status = $response->getStatusCode();
                if (($status === 201 && count(json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR)['tickets'] ?? []) !== 1)
                    || ($status === 409 && ! str_contains((string) $response->getBody(), 'Tickets are unavailable'))) {
                    $status = 500;
                }
            } else {
                $category = TicketCategory::query()->findOrFail($categoryId);
                $action->execute((int) $ids[$i], $category, 1, $prefix.'-'.$i);
                $status = 201;
            }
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
$deadline = time() + 150;
do {
    clearstatcache();
    $ready = count(glob($dir.'/*.ready') ?: []);
    $failed = glob($dir.'/*.failed') ?: [];
    if ($ready === count($children) || $failed) {
        break;
    }
    usleep(20000);
} while (time() < $deadline);
$start = hrtime(true);
touch($dir.'/begin');
$success = count($children) === $workers && $ready === $workers && ! $failed;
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
foreach (glob($dir.'/*') ?: [] as $file) {
    unlink($file);
}
rmdir($dir);
$status = array_count_values(array_column($results, 'status'));
$unexpected = array_diff_key($status, [201 => true, 409 => true]);
if ($unexpected) {
    fwrite(STDERR, 'Unexpected outcomes: '.json_encode($unexpected, JSON_THROW_ON_ERROR)."\n");
}
$latencies = array_column($results, 'milliseconds');
sort($latencies, SORT_NUMERIC);
$sold = (int) DB::table('ticket_categories')->where('id', $categoryId)->value('sold');
$issued = DB::table('tickets')->where('organization_id', $org)->where('event_id', $event)->count();
$payments = DB::table('payment_intents')->where('organization_id', $org)->where('status', 'confirmed')->count();
$p95 = $latencies[max(0, (int) ceil(count($latencies) * 0.95) - 1)] ?? 0;
printf(
    "%d distinct buyers; %d workers; %d stock; %d successful; %d rejected as sold out; %d tickets; %d payments; %.0fms p95 %s time; %.1fs elapsed\n",
    $buyers, count($children), $stock, $status[201] ?? 0, $status[409] ?? 0, $issued, $payments,
    $p95, $overHttp ? 'HTTP' : 'domain', $milliseconds / 1000,
);
exit($success && count($results) === $buyers && ($status[201] ?? 0) === $stock && ($status[409] ?? 0) === $buyers - $stock
    && $sold === $stock && $issued === $stock && $payments === $stock && (! $overHttp || $p95 < 5000) ? 0 : 1);
