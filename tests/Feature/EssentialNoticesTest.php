<?php

use App\Domain\Notifications\EssentialNotices;
use App\Domain\Notifications\NoticeChannel;
use App\Domain\Notifications\NotifyUser;
use App\Domain\Notifications\SandboxNoticeMailer;
use App\Models\Campaign;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;

uses(RefreshDatabase::class);

it('keeps financial and security notices despite optional preferences, with no duplicate deliveries on retry', function () {
    config(['unipass.payment_mode' => 'sandbox', 'unipass.sandbox_notice_email' => true, 'unipass.sandbox_async_contributions' => false]);
    $user = User::create(['name' => 'Donor', 'email' => 'notices@example.test', 'password' => 'sandbox-fixture']);
    $org = Organization::create(['name' => 'Notices College', 'slug' => 'notices-college', 'type' => 'college']);
    $campaign = Campaign::create(['organization_id' => $org->id, 'title' => 'Fixture Campaign', 'status' => 'published', 'currency' => 'TZS']);
    $this->actingAs($user)->putJson('/api/notification-preferences', ['channel' => 'email', 'enabled' => false])->assertOk();
    $this->putJson('/api/notification-preferences', ['channel' => 'in_app', 'enabled' => false])->assertOk();
    $this->withoutVite()->get('/settings/notifications')
        ->assertInertia(fn (AssertableInertia $page) => $page->component('NoticePreferences')->where('preferences.email', false));
    expect(fn () => app(NotifyUser::class)->send($user->id, 'announcement', 'Optional', 'Body'))->toThrow(RuntimeException::class);
    $headers = ['Idempotency-Key' => 'notify-donation'];
    $this->postJson("/api/campaigns/$campaign->id/contribute", ['amount_minor' => 1000], $headers)->assertCreated();
    $this->postJson("/api/campaigns/$campaign->id/contribute", ['amount_minor' => 1000], $headers)->assertCreated();
    for ($i = 0; $i < 2; $i++) {
        app(EssentialNotices::class)->security($user->id, 'fixture-security-event', 'Security change', 'Contact support if unexpected.');
    }
    $this->assertDatabaseCount('notifications', 2);
    $this->assertDatabaseCount('notice_email_outbox', 2);
    $path = tempnam(sys_get_temp_dir(), 'unipass-log-mail-');
    config(['logging.channels.notice_test' => ['driver' => 'single', 'path' => $path], 'mail.mailers.log.channel' => 'notice_test']);
    try {
        expect(app(SandboxNoticeMailer::class)->drain())->toBe(2)->and(app(SandboxNoticeMailer::class)->drain())->toBe(0);
        $logged = file_get_contents($path);
        expect($logged)->toContain('X-UniPass-Notice:', 'To: notices@example.test', 'Security change', 'Sandbox reference:')
            ->and(substr_count($logged, 'X-UniPass-Notice:'))->toBe(2);
    } finally {
        unlink($path);
    }

    expect(DB::table('notice_email_outbox')->whereNotNull('delivered_at')->count())->toBe(2);
});

it('fails closed on unapproved mail transports and defaults future SMS and push to disabled', function () {
    config(['unipass.sandbox_notice_email' => true, 'mail.mailers.log.transport' => 'smtp']);
    Mail::shouldReceive('mailer')->never();
    expect(SandboxNoticeMailer::enabled())->toBeFalse()
        ->and(app(SandboxNoticeMailer::class)->drain())->toBe(0)
        ->and(app('unipass.notice.sms')->deliver('fixture', 'Notice', 'id-1'))->toBeFalse()
        ->and(app('unipass.notice.push')->deliver('fixture', 'Notice', 'id-1'))->toBeFalse();
    $this->app->instance('unipass.notice.push', new class implements NoticeChannel
    {
        public array $delivered = [];

        public function deliver(string $destination, string $message, string $idempotencyKey): bool
        {
            $this->delivered[$idempotencyKey] ??= [$destination, $message];

            return true;
        }
    });
    $fake = app('unipass.notice.push');
    $fake->deliver('test-device', 'Synthetic notice', 'same');
    $fake->deliver('test-device', 'Synthetic notice', 'same');
    expect($fake->delivered)->toHaveCount(1);
});

it('localizes known mandatory notices without changing canonical values or optional content', function () {
    $user = User::create(['name' => 'Synthetic bilingual account', 'email' => 'bilingual@example.test', 'password' => 'sandbox-fixture']);
    $org = Organization::create(['name' => 'Notices College', 'slug' => 'bilingual-notices', 'type' => 'college']);
    $reference = (string) Str::ulid();
    app(EssentialNotices::class)->receipt($user->id, $org->id, 'ticket payment', $reference, 1700, 'TZS');
    app(EssentialNotices::class)->security($user->id, 'synthetic-reset', 'Password changed',
        'Your UniPass password was reset. If you did not request this, contact university support.');
    app(NotifyUser::class)->send($user->id, 'announcement', 'Password changed', 'User-written announcement');
    $this->actingAs($user)->withCredentials()->withUnencryptedCookie('unipass_language', 'sw');
    $response = $this->getJson('/api/notifications')->assertOk()->assertJsonCount(3, 'data')
        ->assertJsonFragment(['title' => 'Malipo ya tiketi yamethibitishwa', 'body' => "Kumbukumbu ya majaribio: $reference. Jumla: TZS 1700. Hakuna fedha halisi zilizotozwa."])
        ->assertJsonFragment(['title' => 'Nenosiri limebadilishwa'])
        ->assertJsonFragment(['title' => 'Password changed', 'body' => 'User-written announcement']);
    expect($response->headers->get('Cache-Control'))->toContain('private', 'no-store');
    $this->withoutVite()->get('/dashboard')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('notifications', fn ($notes) => collect($notes)->contains(fn ($notice) => $notice['title'] === 'Malipo ya tiketi yamethibitishwa')));
    $this->assertDatabaseHas('notifications', ['user_id' => $user->id, 'title' => 'Ticket payment confirmed']);
    $this->withUnencryptedCookie('unipass_language', 'en')->getJson('/api/notifications')->assertOk()
        ->assertJsonFragment(['title' => 'Ticket payment confirmed']);
});
