<?php

use App\Domain\Audit\AuditRecorder;
use App\Domain\Contributions\RunSandboxRecurringContributions;
use App\Domain\Fees\CheckoutFees;
use App\Domain\Ledger\VerifyLedger;
use App\Domain\Notifications\SandboxNoticeMailer;
use App\Domain\Organizations\InstitutionOnboarding;
use App\Domain\Organizations\ManageInstitutions;
use App\Domain\Organizations\PilotRoles;
use App\Domain\Organizations\SandboxInstitutionBilling;
use App\Domain\Partners\PartnerKeys;
use App\Domain\Partners\PartnerWebhooks;
use App\Domain\Payments\ReconcileStatement;
use App\Domain\Payments\SandboxContributionEvents;
use App\Domain\Payments\SandboxTicketEvents;
use App\Domain\Payments\VerifyPaymentRecords;
use App\Domain\Privacy\AccountErasure;
use App\Jobs\ExpireReservations;
use App\Jobs\ExpireSeatHolds;
use App\Jobs\RecordWorkerHeartbeat;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Validation\ValidationException;

Schedule::job(new ExpireReservations)->everyMinute()->withoutOverlapping();
Schedule::job(new ExpireSeatHolds)->everyMinute()->withoutOverlapping();

Artisan::command('reservations:expire', function () {
    dispatch_sync(new ExpireReservations);
    $this->info('Expired stale reservations.');
})->purpose('Release expired ticket reservations');

Artisan::command('seats:expire', function () {
    dispatch_sync(new ExpireSeatHolds);
    $this->info('Expired stale seat holds.');
})->purpose('Release expired seat holds');

Artisan::command('unipass:enroll {organization} {email} {--role=}', function () {
    $organization = DB::table('organizations')->where('slug', $this->argument('organization'))->where('status', 'active')->value('id');
    $user = User::where('email', $this->argument('email'))->first();
    $role = $this->option('role');
    if (! $organization || ! $user || ($role && (! $user->hasVerifiedEmail() || ! isset(PilotRoles::PERMISSIONS[$role])))) {
        $this->error('Use an active organization and a registered user. A role requires a verified email and a supported role name.');

        return 1;
    }

    DB::transaction(function () use ($organization, $user, $role) {
        Organization::query()->whereKey($organization)->lockForUpdate()->firstOrFail();
        DB::table('memberships')->updateOrInsert(
            ['organization_id' => $organization, 'user_id' => $user->id],
            ['status' => 'active', 'updated_at' => now()],
        );
        if ($role) {
            PilotRoles::grant($organization, $user->id, $role);
        }
    });
    $this->info('Membership and any requested pilot role are active.');

    return 0;
})->purpose('Enroll a registered user and optionally grant an organization-scoped pilot role');

Artisan::command('unipass:organization-create {slug} {name} {type} {--parent=}', function () {
    try {
        $organization = app(ManageInstitutions::class)->create($this->argument('slug'), $this->argument('name'), $this->argument('type'), $this->option('parent'));
        $this->info('Created '.$organization->slug.'. Grant the first administrator separately with unipass:enroll.');

        return 0;
    } catch (ValidationException $e) {
        $this->error($e->getMessage());

        return 1;
    }
})->purpose('Create a university, campus, college, department or organization without inheriting privileged access');

Artisan::command('unipass:plan-set {organization} {plan} {--expires=}', function () {
    $org = Organization::where('slug', $this->argument('organization'))->where('status', 'active')->first();
    if (! $org) {
        $this->error('Use an active organization slug.');

        return 1;
    }
    try {
        app(ManageInstitutions::class)->setPlan($org, $this->argument('plan'), $this->option('expires'));
        $this->info('Plan entitlements updated. No money was collected.');

        return 0;
    } catch (ValidationException $e) {
        $this->error($e->getMessage());

        return 1;
    }
})->purpose('Set an approved institutional plan without running external billing');

Artisan::command('unipass:ledger-verify {--organization=}', function () {
    $slug = $this->option('organization');
    $org = $slug ? Organization::where('slug', $slug)->value('id') : null;
    if ($slug && ! $org) {
        $this->error('Unknown organization.');

        return 1;
    }
    $violations = app(VerifyLedger::class)->violations($org ? (int) $org : null);
    if ($violations) {
        Log::critical('Ledger integrity check failed', ['violations' => $violations]);
        $this->error('Ledger integrity violations found (showing at most 100). Investigate and use reversal entries; do not edit the ledger.');
        $this->table(['Transaction ID', 'Organization ID'], $violations);

        return 1;
    }
    $this->info('Ledger integrity check passed.');

    return 0;
})->purpose('Find unbalanced, incomplete or cross-organization ledger postings without modifying data');

Schedule::command('unipass:ledger-verify')->dailyAt('01:00')->timezone('Africa/Dar_es_Salaam')->withoutOverlapping();

Artisan::command('unipass:partner-key-issue {organization} {label} {--days=90}', function () {
    $org = Organization::where('slug', $this->argument('organization'))->where('status', 'active')->first();
    $days = filter_var($this->option('days'), FILTER_VALIDATE_INT);
    if (! $org || $days === false) {
        $this->error('Use an active organization slug and an integer number of days.');

        return 1;
    }
    try {
        $this->line(app(PartnerKeys::class)->issue($org, $this->argument('label'), $days));

        return 0;
    } catch (ValidationException $e) {
        $this->error($e->getMessage());

        return 1;
    }
})->purpose('Issue a read-only public-events key to an approved partner; displays the secret only once');

Artisan::command('unipass:partner-key-revoke {organization} {public_id}', function () {
    $org = Organization::where('slug', $this->argument('organization'))->first();
    if (! $org) {
        $this->error('Unknown organization.');

        return 1;
    }
    app(PartnerKeys::class)->revoke($org, $this->argument('public_id'));
    $this->info('Partner key revoked.');

    return 0;
})->purpose('Revoke a partner key by its public identifier without asking for the secret');

Artisan::command('unipass:sandbox-expire-contributions', function () {
    if (app()->environment(['local', 'testing']) && config('unipass.payment_mode') === 'sandbox') {
        $this->info('Expired '.app(SandboxContributionEvents::class)->expire().' sandbox contribution requests.');
    }
})->purpose('Expire unconfirmed sandbox contribution requests');

Schedule::command('unipass:sandbox-expire-contributions')->everyMinute()->withoutOverlapping();

Artisan::command('unipass:sandbox-run-monthly-contributions', function () {
    $result = app(RunSandboxRecurringContributions::class)->run();
    $this->info($result['started'].' sandbox installments started; '.$result['skipped'].' skipped.');
})->purpose('Process opted-in sandbox installments on their EAT due dates');

Schedule::command('unipass:sandbox-run-monthly-contributions')->everyFiveMinutes()
    ->when(fn () => RunSandboxRecurringContributions::enabled())->withoutOverlapping();

Artisan::command('unipass:fee-set {organization} {operation} {basis_points} {--minimum=0} {--payer=buyer} {--event-type=} {--plan=}', function () {
    $organization = Organization::where('slug', $this->argument('organization'))->where('status', 'active')->first();
    if (! $organization) {
        $this->error('Use an active organization slug.');

        return 1;
    }
    try {
        app(CheckoutFees::class)->set($organization, [
            'operation' => $this->argument('operation'), 'basis_points' => $this->argument('basis_points'),
            'minimum_minor' => $this->option('minimum'), 'payer' => $this->option('payer'),
            'event_type' => $this->option('event-type'), 'plan' => $this->option('plan'),
        ]);
        $this->info('Fee settings saved. Changes apply to new sandbox checkouts only.');

        return 0;
    } catch (ValidationException $e) {
        $this->error($e->getMessage());

        return 1;
    }
})->purpose('Set a tenant fee policy for new ticket or contribution quotes');

Artisan::command('unipass:payments-verify {organization}', function () {
    $org = Organization::query()->where('slug', $this->argument('organization'))->value('id');
    if (! $org) {
        $this->error('Unknown organization.');

        return 2;
    }
    $issues = app(VerifyPaymentRecords::class)->issues((int) $org);
    if ($issues !== []) {
        $this->error('Payment discrepancies found (showing up to 100). No records changed.');
        $this->table(['Record', 'ID', 'Issue'], $issues);

        return 1;
    }
    $this->info('Internal checkout and payment records agree. This does not verify external settlement.');

    return 0;
})->purpose('Check settlement-related payment records for one tenant without changing data');

Artisan::command('unipass:sandbox-expire-tickets', function () {
    if (app()->environment(['local', 'testing']) && config('unipass.payment_mode') === 'sandbox' && config('unipass.sandbox_async_tickets')) {
        $this->info('Expired '.app(SandboxTicketEvents::class)->expire().' sandbox ticket requests.');
    }
})->purpose('Release allocations for unconfirmed sandbox ticket payments');

Schedule::command('unipass:sandbox-expire-tickets')->everyMinute()->withoutOverlapping();

Artisan::command('unipass:reconcile-statement {organization} {provider} {from} {to} {statement}', function () {
    $org = Organization::query()->where('slug', $this->argument('organization'))->value('id');
    $file = $this->argument('statement');
    if (! $org || ! is_file($file) || ! is_readable($file) || filesize($file) > 3_000_000) {
        $this->error('Use a known organization and a readable local CSV file of at most 3 MB.');

        return 2;
    }
    $stream = fopen($file, 'rb');
    if (! $stream) {
        $this->error('Could not open the statement.');

        return 2;
    }
    try {
        $report = app(ReconcileStatement::class)->compare((int) $org, $this->argument('provider'), $this->argument('from'), $this->argument('to'), $stream);
    } catch (ValidationException $e) {
        $this->error($e->getMessage());

        return 2;
    } finally {
        fclose($stream);
    }
    $this->info(sprintf('%d matched / %d local entries / %d statement rows.', $report['matched'], $report['expected'], $report['rows']));
    if ($report['issues'] !== []) {
        $this->error(count($report['issues']).' discrepancies (up to 100 shown). No records changed.');
        $this->table(['CSV row', 'Local payment ID', 'Issue'], array_slice($report['issues'], 0, 100));

        return 1;
    }
    $this->line('The supplied statement agrees with recorded payments. No transfer or ledger entry was made.');

    return 0;
})->purpose('Compare a normalized provider statement to one tenant without changing financial data');

Artisan::command('unipass:runtime-heartbeat {--max-age=180}', function () {
    if (! config('unipass.runtime_heartbeat') || config('queue.default') === 'sync' || config('cache.default') === 'array') {
        $this->error('Runtime heartbeat requires an asynchronous queue and shared cache.');

        return 2;
    }
    $maxAge = filter_var($this->option('max-age'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 30, 'max_range' => 600]]);
    if ($maxAge === false) {
        $this->error('Maximum heartbeat age must be 30 to 600 seconds.');

        return 2;
    }
    foreach (['scheduler', 'worker'] as $role) {
        $lastSeen = Cache::get('unipass:health:'.$role);
        $age = now()->getTimestamp() - (int) $lastSeen;
        if (! is_numeric($lastSeen) || $age < 0 || $age > $maxAge) {
            $this->error(ucfirst($role).' heartbeat stale or missing.');

            return 1;
        }
    }
    $this->info('Scheduler and queue worker heartbeats are fresh.');

    return 0;
})->purpose('Check whether the scheduler and worker have both run recently');

if (config('unipass.runtime_heartbeat') && config('queue.default') !== 'sync' && config('cache.default') !== 'array') {
    Schedule::call(static function (): void {
        Cache::put('unipass:health:scheduler', now()->getTimestamp(), now()->addMinutes(10));
        dispatch(new RecordWorkerHeartbeat);
    })->name('unipass-runtime-heartbeat')->everyMinute()->withoutOverlapping()->onOneServer();
}
Artisan::command('unipass:platform-finance {user_id} {action}', function () {
    $user = User::query()->find($this->argument('user_id'));
    $action = $this->argument('action');
    if (! $user || ! in_array($action, ['grant', 'revoke'], true) || ($action === 'grant' && (! $user->hasVerifiedEmail() || ! $user->mfa_enabled_at))) {
        $this->error('Use an existing user ID and grant or revoke. Grants require verified email and two-step verification.');

        return 1;
    }
    $changed = DB::transaction(function () use ($user, $action) {
        $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
        if ($action === 'grant' && (! $locked->hasVerifiedEmail() || ! $locked->mfa_enabled_at)) {
            return false;
        }
        $before = DB::table('platform_finance_access')->where('user_id', $locked->id)->exists();
        if ($action === 'grant' && ! $before) {
            DB::table('platform_finance_access')->insert(['user_id' => $locked->id, 'created_at' => now(), 'updated_at' => now()]);
        } elseif ($action === 'revoke') {
            DB::table('platform_finance_access')->where('user_id', $locked->id)->delete();
        }
        app(AuditRecorder::class)->record('platform.finance.'.$action, 'platform_finance_access', $locked->id,
            ['allowed' => $before], ['allowed' => $action === 'grant']);

        return true;
    });
    if (! $changed) {
        $this->error('Account is no longer eligible.');

        return 1;
    }
    $this->info('Platform finance grant updated.');

    return 0;
})->purpose('Grant or revoke a verified user’s read-only platform finance access');
Artisan::command('unipass:institution-applications', function () {
    $items = DB::table('institution_applications')->where('status', 'pending')->orderBy('id')->limit(100)->get(['id', 'name', 'slug', 'user_id']);
    $this->table(['Application', 'Institution', 'Identifier', 'Applicant ID'], $items->map(fn ($row) => (array) $row)->all());
})->purpose('List pending university applications for the platform operator');

Artisan::command('unipass:institution-application-decide {id} {decision} {--operator=}', function () {
    $data = validator(['id' => $this->argument('id'), 'decision' => $this->argument('decision'), 'operator' => $this->option('operator')],
        ['id' => 'required|integer|min:1', 'decision' => 'required|in:approve,reject', 'operator' => 'required|string|max:80']);
    try {
        $input = $data->validate();
        $id = app(InstitutionOnboarding::class)->decide((int) $input['id'], $input['decision'] === 'approve', $input['operator']);
        $this->info($id ? 'Approved workspace '.$id.'.' : 'Application rejected.');

        return 0;
    } catch (ValidationException $e) {
        $this->error($e->validator->errors()->first());

        return 1;
    }
})->purpose('Approve or reject a university after offline operator verification');

Artisan::command('unipass:institution-invoice-decide {organization} {invoice} {decision} {--operator=}', function () {
    try {
        $data = validator(['invoice' => $this->argument('invoice'), 'decision' => $this->argument('decision'), 'operator' => $this->option('operator')],
            ['invoice' => 'required|integer|min:1', 'decision' => 'required|in:settle,void', 'operator' => 'required|string|max:80'])->validate();
        $org = Organization::query()->where('slug', $this->argument('organization'))->where('status', 'active')->first();
        if (! $org) {
            $this->error('Unknown active institution.');

            return 1;
        }
        app(SandboxInstitutionBilling::class)->decide($org, (int) $data['invoice'], $data['decision'] === 'settle', $data['operator']);
        $this->info('Sandbox invoice decision saved. No money was transferred.');

        return 0;
    } catch (ValidationException $e) {
        $this->error($e->validator->errors()->first());

        return 1;
    }
})->purpose('Settle or void a sample institution invoice; never charges real money');
Artisan::command('unipass:partner-webhook {organization} {destination} {operation}', function () {
    $organization = Organization::query()->where('slug', $this->argument('organization'))->where('status', 'active')->first();
    $operation = $this->argument('operation');
    if (! $organization || ! in_array($operation, ['enable', 'disable'], true)) {
        $this->error('Use an active organization slug and enable or disable.');

        return 2;
    }
    app(PartnerWebhooks::class)->change($organization, $this->argument('destination'), $operation === 'enable');
    $this->info('Subscription updated. Global delivery configuration is unchanged.');

    return 0;
})->purpose('Manage a tenant subscription using a deployer-approved destination alias');

Artisan::command('unipass:partner-webhooks-send', function () {
    $count = app(PartnerWebhooks::class)->deliverDue();
    $this->info("Processed $count queued partner deliveries.");
})->purpose('Process due public event deliveries when explicitly enabled');

Schedule::command('unipass:partner-webhooks-send')->everyMinute()->withoutOverlapping();
Artisan::command('unipass:privacy-review {request_id} {decision}', function () {
    $id = filter_var($this->argument('request_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $decision = $this->argument('decision');
    if (! $id || ! app(AccountErasure::class)->review($id, $decision)) {
        $this->error('A pending request and an approved or rejected decision are required.');

        return 1;
    }
    $this->info('Review recorded. No account data was erased.');

    return 0;
})->purpose('Record a reversible account-erasure review without deleting records');
Artisan::command('unipass:notices-drain', function () {
    $this->info(app(SandboxNoticeMailer::class)->drain().' sandbox notice emails logged.');
})->purpose('Process queued email notices using the local-only log transport');

Schedule::command('unipass:notices-drain')->everyMinute()->withoutOverlapping();
