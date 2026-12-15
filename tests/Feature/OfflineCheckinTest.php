<?php

use App\Domain\Checkin\TicketToken;
use App\Domain\Organizations\PilotRoles;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('scopes offline fingerprint lists and reconciles provisional admissions exactly once', function () {
    $a = DB::table('organizations')->insertGetId(['name' => 'A', 'slug' => 'offline-a', 'type' => 'college']);
    $b = DB::table('organizations')->insertGetId(['name' => 'B', 'slug' => 'offline-b', 'type' => 'college']);
    $event = fn ($org) => DB::table('events')->insertGetId(['organization_id' => $org, 'title' => 'Test', 'slug' => 'test', 'status' => 'published', 'starts_at' => now(), 'ends_at' => now()->addHour()]);
    $first = $event($a);
    $other = $event($b);
    $publicId = (string) Str::ulid();
    $makeTicket = function ($org, $event, $publicId) {
        $token = app(TicketToken::class)->issue($publicId);
        $order = DB::table('orders')->insertGetId(['organization_id' => $org, 'event_id' => $event, 'public_id' => $publicId]);
        DB::table('tickets')->insert(['organization_id' => $org, 'event_id' => $event, 'order_id' => $order, 'public_id' => $publicId, 'secret_hash' => hash('sha256', $token)]);

        return $token;
    };
    $token = $makeTicket($a, $first, $publicId);
    $makeTicket($b, $other, (string) Str::ulid());
    $user = User::create(['name' => 'Scanner', 'email' => 'offline-scanner@example.test', 'password' => 'test-password-123']);
    DB::table('memberships')->insert(['organization_id' => $a, 'user_id' => $user->id, 'status' => 'active']);
    $path = "/api/events/$first/offline-checkin";
    $this->actingAs($user)->getJson($path)->assertForbidden();
    PilotRoles::grant($a, $user->id, 'scanner');
    $manifest = $this->getJson($path)->assertOk()->assertJsonPath('fingerprints', [hash('sha256', $token)])->json();
    $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
    $this->getJson("/api/events/$other/offline-checkin")->assertForbidden();
    $scan = ['id' => (string) Str::uuid(), 'public_id' => $publicId, 'token' => $token, 'scanned_unix' => now()->getTimestamp(), 'gate' => 'East'];
    $send = fn ($scan) => $this->postJson($path, ['grant' => $manifest['grant'], 'scans' => [$scan]]);
    $send($scan)->assertOk()->assertJsonPath('receipts.0.result', 'valid');
    $send($scan)->assertOk()->assertJsonPath('receipts.0.result', 'valid');
    $send(['id' => (string) Str::uuid()] + $scan)->assertOk()->assertJsonPath('receipts.0.result', 'already_used');
    $this->assertDatabaseCount('checkins', 2);
    $this->travel(31)->minutes();
    $send(['id' => (string) Str::uuid(), 'scanned_unix' => now()->getTimestamp()] + $scan)->assertOk()
        ->assertJsonPath('receipts.0.result', 'offline_window_expired');
    $this->travel(9)->hours();
    $send($scan)->assertForbidden();
});
