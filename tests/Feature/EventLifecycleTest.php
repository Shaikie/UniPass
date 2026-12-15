<?php

use App\Models\Event;
use App\Models\Organization;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

it('closes sales without cancelling paid tickets and keeps private raster covers out of public storage', function () {
    config(['unipass.demo_seed' => true, 'unipass.payment_mode' => 'sandbox']);
    $this->seed(DatabaseSeeder::class);
    Storage::fake('local');
    $organizer = User::where('email', 'organizer@unipass.test')->firstOrFail();
    $student = User::where('email', 'demo@unipass.test')->firstOrFail();
    $scanner = User::where('email', 'scanner@unipass.test')->firstOrFail();
    $org = (int) Organization::where('slug', 'coict')->value('id');
    $event = $this->actingAs($organizer)->postJson('/api/events', [
        'organization_id' => $org, 'title' => 'Lifecycle demo', 'slug' => 'lifecycle-demo',
        'starts_at' => now()->addDay()->toIso8601String(), 'ends_at' => now()->addDays(2)->toIso8601String(),
    ])->assertCreated()->json('id');
    $base = "/api/events/$event";
    $png = fn () => UploadedFile::fake()->createWithContent('test.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScLttAAAAABJRU5ErkJggg=='));
    $this->actingAs($student)->post("$base/cover", ['cover' => $png()], ['Accept' => 'application/json'])->assertForbidden();
    $this->actingAs($organizer)->post("$base/cover", ['cover' => UploadedFile::fake()->createWithContent('bad.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>')], ['Accept' => 'application/json'])->assertUnprocessable();
    $this->post("$base/cover", ['cover' => $png()], ['Accept' => 'application/json'])->assertCreated();
    $record = Event::findOrFail($event);
    Storage::disk('local')->assertExists($record->cover_path);
    expect($record->toArray())->not->toHaveKey('cover_path');
    $this->actingAs($student)->get("/events/$event/cover")->assertNotFound();
    $this->actingAs($organizer)->get("/events/$event/cover")->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
    $this->postJson("$base/lifecycle", ['action' => 'postpone', 'reason' => 'Venue unavailable'])->assertOk()->assertJsonPath('status', 'postponed');
    $this->postJson("$base/lifecycle", ['action' => 'reschedule', 'starts_at' => now()->addDays(3)->toIso8601String(), 'ends_at' => now()->addDays(4)->toIso8601String()])
        ->assertOk()->assertJsonPath('status', 'draft');
    $category = $this->postJson("$base/ticket-categories", ['name' => 'Standard', 'price_minor' => 1000, 'inventory' => 3, 'per_order_limit' => 1])->assertCreated()->json('id');
    $this->postJson("$base/publish")->assertOk();
    $this->actingAs($student)->get("/events/$event/cover")->assertOk()->assertHeader('Content-Type', 'image/png');
    $ticket = $this->postJson("/api/ticket-categories/$category/purchase", ['quantity' => 1], ['Idempotency-Key' => 'lifecycle-before-close'])->assertCreated()->json('tickets.0.public_id');
    $code = $this->getJson("/wallet/$ticket/code")->assertOk()->json('code');
    $this->actingAs($organizer)->postJson("$base/lifecycle", ['action' => 'cancel', 'reason' => 'Venue unavailable'])->assertConflict();
    $this->postJson("$base/lifecycle", ['action' => 'close_registration'])->assertOk()->assertJsonPath('status', 'closed');
    $this->actingAs($student)->postJson("/api/ticket-categories/$category/purchase", ['quantity' => 1], ['Idempotency-Key' => 'lifecycle-after-close'])->assertConflict();
    $this->actingAs($scanner)->postJson("$base/scan", ['public_id' => $ticket, 'token' => $code])->assertOk()->assertJsonPath('result', 'valid');
});
