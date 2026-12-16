<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('streams only the signed-in user’s allowlisted data after password confirmation', function () {
    $user = User::create(['name' => 'Mine', 'email' => 'mine@example.test', 'password' => 'known-test-password']);
    $foreign = User::create(['name' => 'Foreign', 'email' => 'foreign@example.test', 'password' => 'known-test-password']);
    foreach ([$user, $foreign] as $owner) {
        DB::table('student_verifications')->insert([
            'user_id' => $owner->id, 'institution' => 'College', 'student_number' => Crypt::encryptString('student-'.$owner->id),
            'reviewed_by' => $foreign->id, 'review_note' => 'Private review note', 'metadata' => '{"private":"data"}',
        ]);
    }
    $this->actingAs($user)->postJson('/account/privacy/export', ['password' => 'wrong'])->assertUnprocessable();
    $response = $this->post('/account/privacy/export', ['password' => 'known-test-password'])->assertOk();
    expect($response->headers->get('Cache-Control'))->toContain('no-store');
    $data = json_decode($response->streamedContent(), true, 512, JSON_THROW_ON_ERROR);
    expect($data['profile']['email'])->toBe($user->email)
        ->and($data['profile'])->not->toHaveKeys(['password', 'remember_token', 'mfa_secret'])
        ->and($data['student_verifications'])->toHaveCount(1)
        ->and($data['student_verifications'][0]['student_number'])->toBe('student-'.$user->id)
        ->and($data['student_verifications'][0])->not->toHaveKeys(['reviewed_by', 'review_note', 'metadata']);
});

it('keeps erasure review idempotent, restricted, and reversible without deleting the account', function () {
    $user = User::create(['name' => 'Mine', 'email' => 'mine@example.test', 'password' => 'known-test-password']);
    $foreign = User::create(['name' => 'Foreign', 'email' => 'foreign@example.test', 'password' => 'known-test-password']);
    $payload = ['password' => 'known-test-password'];
    $id = $this->actingAs($user)->postJson('/account/privacy/erasure', $payload)->assertCreated()->json('id');
    $this->postJson('/account/privacy/erasure', $payload)->assertCreated()->assertJsonPath('id', $id);
    $this->actingAs($foreign)->postJson("/account/privacy/erasure/$id/withdraw", $payload)->assertNotFound();
    $this->artisan('unipass:privacy-review', ['request_id' => $id, 'decision' => 'approved'])->assertSuccessful();
    $this->assertDatabaseHas('account_erasure_requests', ['id' => $id, 'status' => 'approved']);
    $this->actingAs($user)->postJson("/account/privacy/erasure/$id/withdraw", $payload)->assertOk()->assertJsonPath('status', 'withdrawn');
    $this->artisan('unipass:privacy-review', ['request_id' => $id, 'decision' => 'rejected'])->assertExitCode(1);
    $this->assertDatabaseHas('users', ['id' => $user->id]);
    $this->assertDatabaseHas('audit_logs', ['action' => 'privacy.erasure_withdrawn']);
});
