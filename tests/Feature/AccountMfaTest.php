<?php

use App\Domain\Organizations\PilotRoles;
use App\Models\Organization;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PragmaRX\Google2FA\Google2FA;

uses(RefreshDatabase::class);

it('requires an authenticator for privileged operations and blocks password-only sessions', function () {
    config(['unipass.require_staff_mfa' => true]);
    $org = Organization::create(['name' => 'MFA College', 'slug' => 'mfa-college', 'type' => 'college']);
    $user = User::create(['name' => 'Staff', 'email' => 'mfa-staff@example.test', 'password' => 'local-fixture-password']);
    $user->markEmailAsVerified();
    DB::table('memberships')->insert(['organization_id' => $org->id, 'user_id' => $user->id, 'status' => 'active']);
    PilotRoles::grant($org->id, $user->id, 'organization-admin');
    $path = "/workspaces/$org->id/staff";
    $this->withoutVite()->actingAs($user)->getJson($path)->assertForbidden();
    $this->postJson('/settings/security/setup', ['password' => 'incorrect'])->assertUnprocessable();
    $secret = $this->postJson('/settings/security/setup', ['password' => 'local-fixture-password'])->assertOk()->json('secret');
    $otp = app(Google2FA::class);
    $first = time();
    $this->travelTo(Carbon::createFromTimestamp($first));
    $code = $otp->oathTotp($secret, intdiv($first, 30));
    $recovery = $this->postJson('/settings/security/enable', ['code' => $code])->assertOk()->assertJsonCount(8, 'recoveryCodes')->json('recoveryCodes');
    expect(DB::table('users')->where('id', $user->id)->value('mfa_secret'))->not->toBe($secret);
    $this->get($path)->assertOk();
    $this->post('/logout')->assertRedirect('/');
    $this->post('/login', ['email' => $user->email, 'password' => 'local-fixture-password'])->assertRedirect(route('mfa.challenge'));
    $this->assertGuest();
    $this->getJson($path)->assertUnauthorized();
    $this->postJson('/mfa/challenge', ['code' => $code])->assertUnprocessable();
    $this->post('/mfa/challenge', ['code' => $recovery[0]])->assertRedirect('/dashboard');
    $this->assertAuthenticatedAs($user);
    $this->get($path)->assertOk();
    $this->post('/logout')->assertRedirect('/');
    $this->travelTo(Carbon::createFromTimestamp($first + 61));
    $this->post('/login', ['email' => $user->email, 'password' => 'local-fixture-password'])->assertRedirect(route('mfa.challenge'));
    $this->postJson('/mfa/challenge', ['code' => $recovery[0]])->assertUnprocessable();
    $later = $first + 90;
    $this->travelTo(Carbon::createFromTimestamp($later));
    $this->post('/mfa/challenge', ['code' => $otp->oathTotp($secret, intdiv($later, 30))])->assertRedirect('/dashboard');
    $this->get($path)->assertOk();
});

it('returns to sign-in when a pending challenge is incomplete', function () {
    $this->withSession(['mfa_login' => ['expires' => now()->addMinute()->getTimestamp()]])
        ->get('/mfa/challenge')->assertRedirect(route('login'));
    $this->assertGuest();
});
