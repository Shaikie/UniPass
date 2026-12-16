<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;
use Laravel\Socialite\Two\InvalidStateException;
use Laravel\Socialite\Two\User as GoogleUser;

uses(RefreshDatabase::class);

it('does not auto-link matching emails and keeps authenticator checks for linked sign-in', function () {
    $account = User::create(['name' => 'OAuth user', 'email' => 'google-fixture@example.test', 'password' => 'synthetic-account-password']);
    $account->markEmailAsVerified();
    $this->get('/oauth/google')->assertNotFound();
    config(['services.google' => ['client_id' => 'fixture-client', 'client_secret' => 'fixture-secret', 'redirect' => 'https://sandbox.example.test/oauth/google/callback']]);
    $provider = Mockery::mock(GoogleProvider::class);
    $provider->shouldReceive('scopes')->with(['openid', 'email'])->andReturnSelf();
    $provider->shouldReceive('redirect')->andReturn(redirect('https://accounts.google.com/o/oauth2/v2/auth?state=fixture'));
    $remote = (new GoogleUser)->setRaw(['sub' => 'fixture-google-subject', 'email' => $account->email, 'email_verified' => true]);
    $provider->shouldReceive('user')->andReturn($remote);
    Socialite::shouldReceive('driver')->with('google')->andReturn($provider);

    $this->get('/oauth/google')->assertRedirectContains('accounts.google.com');
    $this->get('/oauth/google/callback?code=fixture&state=fixture')->assertRedirect('/login');
    $this->assertGuest();
    expect($account->fresh()->google_subject)->toBeNull();

    $this->actingAs($account)->post('/settings/security/link-google', ['password' => 'wrong'])->assertSessionHasErrors('password');
    $this->post('/settings/security/link-google', ['password' => 'synthetic-account-password'])->assertRedirectContains('accounts.google.com');
    $this->get('/oauth/google/callback?code=fixture&state=fixture')->assertRedirect('/settings/security');
    expect($account->fresh()->google_subject)->toBe('fixture-google-subject');

    $this->post('/logout')->assertRedirect('/');
    $account->forceFill(['mfa_enabled_at' => now(), 'mfa_secret' => 'TESTONLYMFAFIXTURE'])->save();
    $this->get('/oauth/google')->assertRedirectContains('accounts.google.com');
    $this->get('/oauth/google/callback?code=fixture&state=fixture')->assertRedirect(route('mfa.challenge'));
    $this->assertGuest();
});

it('rejects a callback when the provider cannot verify the OAuth state', function () {
    config(['services.google' => ['client_id' => 'fixture-client', 'client_secret' => 'fixture-secret', 'redirect' => 'https://sandbox.example.test/oauth/google/callback']]);
    $provider = Mockery::mock(GoogleProvider::class);
    $provider->shouldReceive('user')->andThrow(new InvalidStateException);
    Socialite::shouldReceive('driver')->with('google')->andReturn($provider);
    $this->withSession(['google_oauth_intent' => ['mode' => 'login', 'expires' => now()->addMinute()->getTimestamp()]])
        ->get('/oauth/google/callback?code=fixture&state=bad-state')->assertRedirect('/login');
    $this->assertGuest();
});

it('requires a well-formed subject in the verified Google profile', function () {
    config(['services.google' => ['client_id' => 'fixture-client', 'client_secret' => 'fixture-secret', 'redirect' => 'https://sandbox.example.test/oauth/google/callback']]);
    $provider = Mockery::mock(GoogleProvider::class);
    $remote = (new GoogleUser)->setRaw(['sub' => null, 'email' => 'fixture@example.test', 'email_verified' => true]);
    $provider->shouldReceive('user')->andReturn($remote);
    Socialite::shouldReceive('driver')->with('google')->andReturn($provider);

    $this->withSession(['google_oauth_intent' => ['mode' => 'login', 'expires' => now()->addMinute()->getTimestamp()]])
        ->get('/oauth/google/callback?code=fixture&state=fixture')->assertRedirect('/login');
    $this->assertGuest();
});
