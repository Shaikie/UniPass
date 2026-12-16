<?php

use App\Models\Event;
use App\Models\Organization;
use App\Models\TicketCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('lets the first eligible group claim together without queue jumping or tenant leakage', function () {
    config(['unipass.payment_mode' => 'sandbox']);
    $org = Organization::create(['name' => 'Queue college', 'slug' => 'queue-college', 'type' => 'college']);
    $event = Event::create(['organization_id' => $org->id, 'title' => 'Queue event', 'slug' => 'queue-event', 'status' => 'published',
        'starts_at' => now()->addDay(), 'ends_at' => now()->addDays(2)]);
    $category = TicketCategory::create(['event_id' => $event->id, 'name' => 'Regular', 'inventory' => 3, 'sold' => 2, 'price_minor' => 1000, 'per_order_limit' => 3]);
    $users = [];
    foreach (['first', 'second', 'outsider'] as $name) {
        $users[$name] = User::create(['name' => $name, 'email' => $name.'@waitlist.example.test', 'password' => 'test-password']);
        if ($name !== 'outsider') {
            DB::table('memberships')->insert(['organization_id' => $org->id, 'user_id' => $users[$name]->id, 'status' => 'active']);
        }
    }
    $endpoint = "/api/ticket-categories/$category->id";
    $request = fn ($user, $operation, $data = []) => $this->actingAs($users[$user])->postJson("$endpoint/waitlist", ['operation' => $operation] + $data);
    $request('outsider', 'join', ['quantity' => 2])->assertForbidden();
    $request('first', 'join', ['quantity' => 2])->assertOk()->assertJsonPath('position', 1);
    $request('first', 'join', ['quantity' => 2])->assertOk()->assertJsonPath('position', 1);
    $request('second', 'join', ['quantity' => 1])->assertOk()->assertJsonPath('position', 2);
    $request('second', 'claim')->assertConflict();
    $request('first', 'claim')->assertConflict();
    $category->update(['sold' => 1]);
    $this->actingAs($users['second'])->postJson("$endpoint/reserve", ['quantity' => 1])->assertConflict();
    $this->postJson("$endpoint/purchase", ['quantity' => 1], ['Idempotency-Key' => 'no-jump'])->assertConflict();
    $request('first', 'claim')->assertOk()->assertJsonPath('status', 'claimed');
    $request('first', 'claim')->assertConflict();
    $hold = DB::table('reservations')->where('user_id', $users['first']->id)->first();
    $this->assertDatabaseHas('reservations', ['id' => $hold->id, 'quantity' => 2, 'status' => 'held']);
    $this->postJson("$endpoint/purchase", ['quantity' => 2, 'hold_key' => $hold->hold_key], ['Idempotency-Key' => 'group-purchase'])
        ->assertCreated()->assertJsonCount(2, 'tickets');
    $request('second', 'status')->assertOk()->assertJsonPath('position', 1);
    $request('second', 'leave')->assertOk()->assertJsonPath('status', 'not_queued');
    $this->assertDatabaseHas('audit_logs', ['action' => 'ticket_waitlist.claimed', 'organization_id' => $org->id]);
});
