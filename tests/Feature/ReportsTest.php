<?php

use App\Domain\Organizations\PilotRoles;
use App\Models\Event;
use App\Models\Organization;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;

uses(RefreshDatabase::class);

it('filters reporting by tenant and EAT dates and restricts financial totals to finance staff', function () {
    $this->travelTo(Carbon::parse('2026-12-15 20:30:00', 'UTC'));
    config(['unipass.demo_seed' => true, 'unipass.payment_mode' => 'sandbox']);
    $this->seed(DatabaseSeeder::class);
    $org = (int) Organization::where('slug', 'coict')->value('id');
    $other = (int) Organization::where('slug', 'udsm')->value('id');
    $student = User::where('email', 'demo@unipass.test')->firstOrFail();
    $organizer = User::where('email', 'organizer@unipass.test')->firstOrFail();
    $finance = User::where('email', 'finance@unipass.test')->firstOrFail();
    $event = Event::where('organization_id', $org)->firstOrFail();
    $category = $event->ticketCategories()->firstOrFail();
    $event->update(['title' => '=Formula-like name']);
    $base = "/workspaces/$org/reports";
    $this->withoutVite()->actingAs($student)->getJson($base)->assertForbidden();
    $raw = $this->postJson("/api/ticket-categories/{$category->id}/purchase", ['quantity' => 1], ['Idempotency-Key' => 'reports-first-sale'])->assertCreated()->json();
    $payment = DB::table('payment_intents')->where('order_id', $raw['id'])->first();
    $otherEvent = DB::table('events')->insertGetId([
        'organization_id' => $other, 'title' => 'Other tenant event', 'slug' => 'other-report-event',
        'starts_at' => now(), 'ends_at' => now()->addDay(),
    ]);
    $otherOrder = DB::table('orders')->insertGetId([
        'organization_id' => $other, 'event_id' => $otherEvent, 'status' => 'paid',
        'public_id' => 'other-test-order', 'total_minor' => 80000000, 'created_at' => now(),
    ]);
    DB::table('payment_intents')->insert([
        'order_id' => $otherOrder, 'organization_id' => $other, 'idempotency_key' => 'other-tenant-report-test', 'provider' => 'sandbox',
        'status' => 'confirmed', 'amount_minor' => 80000000, 'fee_minor' => 0, 'currency' => 'TZS', 'created_at' => now(),
    ]);
    DB::table('memberships')->insert(['organization_id' => $other, 'user_id' => $finance->id, 'status' => 'active']);
    PilotRoles::grant($other, $finance->id, 'finance');
    $this->actingAs($organizer)->get("$base?from=2026-12-15&to=2026-12-15")
        ->assertInertia(fn (AssertableInertia $page) => $page->component('Reports')->has('events.data', 1)->where('metrics', null));
    $this->actingAs($finance)->get("$base?from=2026-12-16&to=2026-12-16")
        ->assertInertia(fn (AssertableInertia $page) => $page->where('metrics.Ticket payments', 0)->has('events.data', 0));
    $this->get("$base?from=2026-12-15&to=2026-12-15")
        ->assertInertia(fn (AssertableInertia $page) => $page->where('metrics.Ticket payments', (int) $payment->amount_minor));
    $csv = $this->get("$base?from=2026-12-15&to=2026-12-15&format=csv")->assertOk()->assertDownload('unipass-report-2026-12-15-2026-12-15.csv')->streamedContent();
    expect($csv)->toContain("'=Formula-like name")->not->toContain($student->email);
    $this->getJson("$base?from=2026-12-16&to=2026-12-15")->assertUnprocessable();
});
