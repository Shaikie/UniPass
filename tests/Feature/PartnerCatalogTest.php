<?php

use App\Domain\Partners\PartnerKeys;
use App\Models\Organization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('limits partner keys to public events in exactly one organization and enforces paging, expiry and revocation', function () {
    $home = Organization::create(['slug' => 'partner-home', 'name' => 'Partner home', 'type' => 'college']);
    $away = Organization::create(['slug' => 'partner-away', 'name' => 'Other tenant', 'type' => 'college', 'parent_id' => $home->id]);
    $record = fn (int $org, string $title, string $visibility, string $status) => DB::table('events')->insertGetId([
        'organization_id' => $org, 'title' => $title, 'slug' => str_replace(' ', '-', strtolower($title)),
        'visibility' => $visibility, 'status' => $status, 'starts_at' => now(), 'ends_at' => now()->addDays(2),
    ]);
    $next = $record($home->id, 'Public A', 'public', 'published');
    $record($home->id, 'Public B', 'public', 'registration_open');
    $record($home->id, 'Hidden event', 'private', 'published');
    $record($home->id, 'Members event', 'restricted', 'published');
    $record($home->id, 'Draft event', 'public', 'draft');
    $record($away->id, 'Other institution event', 'public', 'published');

    $keys = app(PartnerKeys::class);
    $token = $keys->issue($home, 'Local fixture', 1);
    [$prefix, $secret] = explode('.', $token);
    $publicId = substr($prefix, 4);
    $url = '/api/v1/organizations/'.$home->slug.'/events';
    $this->getJson($url)->assertUnauthorized();
    $this->withToken($token)->getJson($url.'?limit=1')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.title', 'Public A')->assertJsonPath('next_after', $next);
    $this->getJson($url.'?after='.$next)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.title', 'Public B')->assertJsonPath('next_after', null);
    $this->getJson('/api/v1/organizations/'.$away->slug.'/events')->assertUnauthorized();
    expect(DB::table('partner_keys')->where('public_id', $publicId)->value('secret_hash'))->toBe(hash('sha256', $secret));
    $this->travel(1)->day();
    $this->getJson($url)->assertUnauthorized();
    $this->travelBack();
    $keys->revoke($home, $publicId);
    $this->getJson($url)->assertUnauthorized();
    $this->assertDatabaseHas('audit_logs', ['action' => 'partner.key.revoked', 'entity_id' => $publicId]);
});
