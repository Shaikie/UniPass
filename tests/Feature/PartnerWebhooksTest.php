<?php

use App\Domain\Organizations\PilotRoles;
use App\Domain\Partners\PartnerWebhookDestination;
use App\Domain\Partners\PartnerWebhooks;
use App\Models\Event;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

it('queues public events for the approved tenant and sends stable signed idempotent retries', function () {
    $secret = str_repeat('test-key-', 8);
    $destination = 'https://partner.example.test/events';
    config(['partner_webhooks.destinations' => ['partner' => ['organization' => 'tenant-one', 'url' => $destination, 'secret' => $secret]]]);
    $org = Organization::create(['name' => 'Tenant one', 'slug' => 'tenant-one', 'type' => 'college']);
    $other = Organization::create(['name' => 'Tenant two', 'slug' => 'tenant-two', 'type' => 'college']);
    $organizer = User::create(['name' => 'Organizer', 'email' => 'webhooks@example.test', 'password' => 'test-password']);
    DB::table('memberships')->insert(['organization_id' => $org->id, 'user_id' => $organizer->id, 'status' => 'active']);
    PilotRoles::grant($org->id, $organizer->id, 'organizer');
    $this->artisan('unipass:partner-webhook', ['organization' => $org->slug, 'destination' => 'partner', 'operation' => 'enable'])->assertSuccessful();
    expect(app(PartnerWebhookDestination::class)->settings('partner', $other->slug))->toBeNull();
    $event = fn ($organization, $slug, $visibility) => Event::create([
        'organization_id' => $organization->id, 'title' => $slug, 'slug' => $slug, 'status' => 'draft', 'visibility' => $visibility,
        'starts_at' => now()->addDay(), 'ends_at' => now()->addDays(2),
    ]);
    $public = $event($org, 'public-event', 'public');
    $private = $event($org, 'private-event', 'private');
    $unrelated = $event($other, 'other-event', 'public');
    $this->actingAs($organizer)->postJson("/api/events/$public->id/publish")->assertOk();
    $private->update(['status' => 'published']);
    $unrelated->update(['status' => 'published']);
    app(PartnerWebhooks::class)->queue($public->refresh());
    $this->assertDatabaseCount('partner_webhook_deliveries', 1);
    $delivery = DB::table('partner_webhook_deliveries')->first();

    Http::preventStrayRequests();
    Http::fake([$destination => Http::sequence()->push('hidden remote body', 503)->push('', 204)]);
    expect(app(PartnerWebhooks::class)->deliverDue())->toBe(0);
    Http::assertNothingSent();
    config(['partner_webhooks.enabled' => true]);
    $this->artisan('unipass:partner-webhooks-send')->assertSuccessful();
    $public->update(['title' => 'Updated event title']);
    expect(app(PartnerWebhooks::class)->deliverDue())->toBe(0);
    $this->travel(2)->minutes();
    $this->artisan('unipass:partner-webhooks-send')->assertSuccessful();
    Http::assertSentCount(2);
    Http::assertSent(function (Request $request) use ($delivery, $secret) {
        $body = $request->body();
        $time = $request->header('X-UniPass-Timestamp')[0];
        $expected = hash_hmac('sha256', $time.'.'.$body, $secret);

        return $request->hasHeader('X-UniPass-Signature', $expected)
            && $request->hasHeader('X-UniPass-Event-Id', $delivery->public_id)
            && json_decode($body, true)['event']['title'] === 'public-event'
            && ! str_contains($body, $secret);
    });
    expect(Http::recorded()[0][0]->body())->toBe(Http::recorded()[1][0]->body());
    $this->assertDatabaseHas('partner_webhook_deliveries', ['id' => $delivery->id, 'status' => 'delivered', 'attempts' => 2, 'last_http_status' => 204]);
    $next = $event($org, 'another-event', 'public');
    $next->update(['status' => 'published']);
    $this->artisan('unipass:partner-webhook', ['organization' => $org->slug, 'destination' => 'partner', 'operation' => 'disable'])->assertSuccessful();
    expect(app(PartnerWebhooks::class)->deliverDue())->toBe(0);
    Http::assertSentCount(2);
    $this->assertDatabaseHas('partner_webhook_deliveries', ['event_id' => $next->id, 'status' => 'cancelled']);
});

it('rejects unsafe endpoint schemes, authorities, IPs and query credentials before DNS or HTTP', function () {
    foreach (['http://example.test/', 'https://127.0.0.1/', 'https://[::1]/', 'https://localhost/', 'https://foo.internal/',
        'https://user@foo.test/', 'https://foo.test:8080/', 'https://foo.test/?token=secret'] as $url) {
        config(['partner_webhooks.destinations' => ['bad' => ['organization' => 'tenant', 'url' => $url, 'secret' => str_repeat('x', 32)]]]);
        expect(app(PartnerWebhookDestination::class)->transport('bad', 'tenant'))->toBeNull();
    }
});
