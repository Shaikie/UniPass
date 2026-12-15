<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;

uses(RefreshDatabase::class);

it('shows only own recent login actions and revokes only own other sessions', function () {
    config(['session.driver' => 'database']);
    $user = User::create(['name' => 'Session owner', 'email' => 'owner@example.test', 'password' => 'synthetic-user-password']);
    $other = User::create(['name' => 'Other account', 'email' => 'other@example.test', 'password' => 'another-fixture-password']);
    foreach ([[$user->id, 'account.login.mfa', now()], [$other->id, 'account.login.google', now()], [$user->id, 'account.logout', now()->subDays(31)]] as [$id, $action, $time]) {
        DB::table('audit_logs')->insert(['actor_id' => $id, 'entity_type' => User::class, 'entity_id' => (string) $id,
            'action' => $action, 'created_at' => $time, 'ip' => '192.0.2.1', 'user_agent' => 'not-exposed']);
    }
    DB::table('sessions')->insert([
        ['id' => 'owned-elsewhere-session', 'user_id' => $user->id, 'payload' => '', 'last_activity' => now()->timestamp],
        ['id' => 'different-user-session', 'user_id' => $other->id, 'payload' => '', 'last_activity' => now()->timestamp],
    ]);
    $this->withoutVite()->actingAs($user)->get('/settings/security')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->has('loginActivity', 1)->where('loginActivity.0.action', 'account.login.mfa')->missing('loginActivity.0.ip')->missing('loginActivity.0.user_agent')
        ->where('canRevokeOtherSessions', true)->etc());
    $this->postJson('/settings/security/revoke-other-sessions', ['password' => 'wrong'])->assertUnprocessable();
    $this->assertDatabaseHas('sessions', ['id' => 'owned-elsewhere-session']);
    $this->postJson('/settings/security/revoke-other-sessions', ['password' => 'synthetic-user-password'])->assertNoContent();
    $this->assertDatabaseMissing('sessions', ['id' => 'owned-elsewhere-session']);
    $this->assertDatabaseHas('sessions', ['id' => 'different-user-session']);
    $this->assertDatabaseHas('audit_logs', ['actor_id' => $user->id, 'action' => 'account.sessions.revoked']);
    $this->get('/settings/security')->assertOk();
});
