<?php

use App\Domain\Checkin\TicketToken;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

it('rejects unauthorized scanners and never links a foreign ticket to a check-in', function () {
    // Supply a real session CSRF token; keep production middleware enabled.
    $csrf = Str::random(40);
    $this->withSession(['_token' => $csrf])->withHeader('X-CSRF-TOKEN', $csrf);
    DB::beginTransaction();
    try {
        $suffix = (string) Str::uuid();
        $a = DB::table('organizations')->insertGetId(['name' => 'A', 'slug' => 'a-'.$suffix, 'type' => 'college', 'status' => 'active']);
        $b = DB::table('organizations')->insertGetId(['name' => 'B', 'slug' => 'b-'.$suffix, 'type' => 'college', 'status' => 'active']);
        $user = User::create(['name' => 'Scanner', 'email' => $suffix.'@example.test', 'password' => 'test-password-123']);
        foreach ([$a, $b] as $org) {
            DB::table('memberships')->insert(['organization_id' => $org, 'user_id' => $user->id, 'status' => 'active']);
        }
        $event = fn ($org) => DB::table('events')->insertGetId(['organization_id' => $org, 'title' => 'Test', 'slug' => 'test', 'status' => 'published', 'starts_at' => now(), 'ends_at' => now()->addHour()]);
        $eventA = $event($a);
        $eventB = $event($b);
        $order = DB::table('orders')->insertGetId(['organization_id' => $b, 'event_id' => $eventB, 'user_id' => $user->id, 'public_id' => $suffix]);
        $ticket = DB::table('tickets')->insertGetId(['organization_id' => $b, 'event_id' => $eventB, 'order_id' => $order, 'public_id' => $suffix, 'secret_hash' => hash('sha256', 'test')]);
        $this->actingAs($user)->postJson('/api/events/'.$eventA.'/scan', ['public_id' => $suffix])->assertForbidden();
        $permission = DB::table('permissions')->where('name', 'tickets.scan')->where('guard_name', 'web')->value('id');
        $permission ??= DB::table('permissions')->insertGetId(['name' => 'tickets.scan', 'guard_name' => 'web']);
        $role = DB::table('roles')->insertGetId(['organization_id' => $a, 'name' => 'scanner', 'guard_name' => 'web']);
        DB::table('role_has_permissions')->insert(['role_id' => $role, 'permission_id' => $permission]);
        DB::table('role_assignments')->insert(['organization_id' => $a, 'user_id' => $user->id, 'role_id' => $role, 'starts_at' => now()->subMinute()]);
        $this->postJson('/api/events/'.$eventB.'/scan', ['public_id' => $suffix])->assertForbidden();
        $foreignToken = app(TicketToken::class)->issue($suffix);
        $this->postJson('/api/events/'.$eventA.'/scan', ['public_id' => $suffix, 'token' => $foreignToken])->assertOk()->assertJson(['result' => 'invalid']);
        $this->assertDatabaseHas('checkins', ['organization_id' => $a, 'event_id' => $eventA, 'ticket_id' => null, 'result' => 'invalid']);
        $this->assertDatabaseHas('tickets', ['id' => $ticket, 'status' => 'valid']);
        $localId = (string) Str::uuid();
        $localToken = app(TicketToken::class)->issue($localId);
        $localOrder = DB::table('orders')->insertGetId(['organization_id' => $a, 'event_id' => $eventA, 'user_id' => $user->id, 'public_id' => $localId]);
        $localTicket = DB::table('tickets')->insertGetId(['organization_id' => $a, 'event_id' => $eventA, 'order_id' => $localOrder, 'public_id' => $localId, 'secret_hash' => hash('sha256', $localToken)]);
        $this->postJson('/api/events/'.$eventA.'/scan', ['public_id' => $localId])->assertOk()->assertJson(['result' => 'invalid']);
        $this->postJson('/api/events/'.$eventA.'/scan', ['public_id' => $localId, 'token' => $foreignToken])->assertOk()->assertJson(['result' => 'invalid']);
        $this->assertDatabaseHas('tickets', ['id' => $localTicket, 'status' => 'valid']);
        $this->postJson('/api/events/'.$eventA.'/scan', ['public_id' => $localId, 'token' => $localToken])->assertOk()->assertJson(['result' => 'valid']);
        $this->assertDatabaseHas('tickets', ['id' => $localTicket, 'status' => 'used']);
        $this->postJson('/api/events/'.$eventA.'/scan', ['public_id' => $localId, 'token' => $localToken])->assertOk()->assertJson(['result' => 'already_used']);
        $this->assertDatabaseHas('checkins', ['organization_id' => $a, 'event_id' => $eventA, 'ticket_id' => $localTicket, 'result' => 'valid']);
        $this->assertDatabaseHas('checkins', ['organization_id' => $a, 'event_id' => $eventA, 'ticket_id' => $localTicket, 'result' => 'already_used']);
        expect(DB::table('checkins')->where('ticket_id', $localTicket)->where('result', 'valid')->count())->toBe(1);

    } finally {
        DB::rollBack();
    }
});
