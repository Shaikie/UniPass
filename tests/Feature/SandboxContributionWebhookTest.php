<?php

use App\Domain\Organizations\PilotRoles;
use App\Models\Campaign;
use App\Models\Organization;
use App\Models\PaymentIntent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('posts only verified sandbox contributions and keeps delayed failure and expiry idempotent', function () {
    $secret = str_repeat('sandbox-fixture-', 4);
    config(['unipass.payment_mode' => 'sandbox', 'unipass.sandbox_async_contributions' => true, 'unipass.sandbox_webhook_secret' => $secret]);
    $org = Organization::create(['name' => 'Contribution test', 'slug' => 'contribution-test', 'type' => 'college']);
    $campaign = Campaign::create(['organization_id' => $org->id, 'title' => 'Club drive', 'status' => 'published', 'currency' => 'TZS']);
    $student = User::create(['name' => 'Synthetic donor', 'email' => 'webhook-donor@example.test', 'password' => 'sandbox-login-fixture']);
    $start = function (string $key) use ($campaign, $student): PaymentIntent {
        $result = $this->actingAs($student)->postJson("/api/campaigns/$campaign->id/contribute", ['amount_minor' => 10000], ['Idempotency-Key' => $key])
            ->assertCreated()->assertJsonPath('status', 'pending')->json();

        return PaymentIntent::where('contribution_id', $result['id'])->firstOrFail();
    };
    $event = function (PaymentIntent $payment, string $eventId, string $type = 'payment.confirmed', bool $badSignature = false) use ($secret) {
        $body = json_encode([
            'id' => $eventId, 'type' => $type, 'reference' => $payment->provider_reference,
            'amount_minor' => $payment->amount_minor, 'currency' => $payment->currency,
        ]);
        $time = now()->getTimestamp();

        return $this->call('POST', '/api/sandbox/webhooks/contributions', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_UNIPASS_TIMESTAMP' => (string) $time,
            'HTTP_X_UNIPASS_SIGNATURE' => $badSignature ? str_repeat('0', 64) : hash_hmac('sha256', $time.'.'.$body, $secret),
        ], $body);
    };
    $first = $start('async-key-1');
    $event($first, 'test-success', badSignature: true)->assertUnauthorized();
    $this->assertDatabaseCount('ledger_transactions', 0);
    $event($first, 'test-success')->assertOk()->assertJsonPath('result', 'confirmed');
    $event($first, 'test-success')->assertOk()->assertJsonPath('result', 'duplicate');
    $event($first, 'out-of-order-failure', 'payment.failed')->assertOk()->assertJsonPath('result', 'recorded_without_change');
    expect($first->fresh()->status)->toBe('confirmed');

    $failed = $start('async-key-2');
    $event($failed, 'test-failure', 'payment.failed')->assertOk()->assertJsonPath('result', 'failed');
    $event($failed, 'late-success-after-failure')->assertOk()->assertJsonPath('result', 'review_required');
    expect($failed->fresh()->status)->toBe('review_required');
    $retry = $start('async-key-retry');
    $event($retry, 'success-on-retry')->assertOk()->assertJsonPath('result', 'confirmed');

    $expired = $start('async-key-expiry');
    $this->travel(11)->minutes();
    $this->artisan('unipass:sandbox-expire-contributions')->assertExitCode(0);
    expect($expired->fresh()->status)->toBe('expired');
    $event($expired, 'late-success-after-expiry')->assertOk()->assertJsonPath('result', 'review_required');
    expect(DB::table('ledger_transactions')->where('organization_id', $org->id)->count())->toBe(2);
    expect(DB::table('contributions')->where('organization_id', $org->id)->where('status', 'confirmed')->count())->toBe(2);
    $approvers = [];
    foreach (['contribution-clerk', 'contribution-approver'] as $actor) {
        $operator = User::create(['name' => $actor, 'email' => $actor.'@example.test', 'password' => 'fixture-password']);
        DB::table('memberships')->insert(['organization_id' => $org->id, 'user_id' => $operator->id, 'status' => 'active']);
        PilotRoles::grant($org->id, $operator->id, 'finance-approver');
        $approvers[] = $operator;
    }
    $refund = $this->actingAs($approvers[0])->postJson("/api/payments/$expired->id/late-refund", ['reason' => 'Donation callback arrived after expiry.'])
        ->assertCreated()->json('id');
    $this->actingAs($approvers[1])->postJson("/api/refunds/$refund/decision", ['decision' => 'approved'])->assertOk();
    expect($expired->fresh()->status)->toBe('compensated');
    $this->assertDatabaseHas('contributions', ['id' => $expired->contribution_id, 'status' => 'compensated']);
    expect(DB::table('ledger_transactions')->where('organization_id', $org->id)->count())->toBe(2);
    $this->artisan('unipass:payments-verify', ['organization' => $org->slug])->assertSuccessful();
});
