<?php

use App\Domain\Ticketing\PurchaseTicket;
use App\Models\TicketCategory;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('transfers a valid ticket to an eligible recipient and invalidates the previous QR without moving funds', function () {
    config(['unipass.payment_mode' => 'sandbox', 'unipass.demo_seed' => true]);
    $this->seed(DatabaseSeeder::class);
    $owner = User::where('email', 'demo@unipass.test')->firstOrFail();
    $recipient = User::where('email', 'organizer@unipass.test')->firstOrFail();
    $scanner = User::where('email', 'scanner@unipass.test')->firstOrFail();
    $category = TicketCategory::where('name', 'Regular')->firstOrFail();
    $order = app(PurchaseTicket::class)->execute($owner->id, $category, 1, 'transfer-fixture');
    $ticket = $order->tickets->sole();
    $old = $this->actingAs($owner)->getJson("/wallet/$ticket->public_id/code")->assertOk()->json('code');
    $path = "/api/tickets/$ticket->public_id/transfers";
    $this->postJson($path, ['email' => 'nobody@example.test'])->assertUnprocessable();
    $first = $this->postJson($path, ['email' => $recipient->email])->assertCreated()->json('id');
    $this->travel(25)->hours();
    $this->actingAs($recipient)->postJson("/api/ticket-transfers/$first/decision", ['decision' => 'accept'])->assertConflict();
    $code = $this->actingAs($owner)->postJson($path, ['email' => $recipient->email])->assertCreated()->json('id');
    $decision = "/api/ticket-transfers/$code/decision";
    $this->postJson($decision, ['decision' => 'accept'])->assertNotFound();
    $this->actingAs($recipient)->postJson($decision, ['decision' => 'accept'])->assertOk()->assertJsonPath('status', 'accepted');
    $this->postJson($decision, ['decision' => 'accept'])->assertOk();
    $current = $ticket->fresh();
    expect($current->public_id)->not->toBe($ticket->public_id)
        ->and($current->user_id)->toBe($recipient->id)
        ->and($category->fresh()->sold)->toBe(1);
    $this->getJson("/wallet/$current->public_id/code")->assertOk();
    $this->actingAs($owner)->getJson("/wallet/$current->public_id/code")->assertNotFound();
    $this->getJson("/wallet/$ticket->public_id/code")->assertNotFound();
    $payment = DB::table('payment_intents')->where('order_id', $order->id)->value('id');
    $this->postJson("/api/payments/$payment/refund")->assertConflict();
    $this->actingAs($scanner)->postJson("/api/events/$ticket->event_id/scan", ['public_id' => $ticket->public_id, 'token' => $old])
        ->assertOk()->assertJsonPath('result', 'invalid');
    $this->assertDatabaseCount('ledger_transactions', 2);
    $this->assertDatabaseHas('audit_logs', ['action' => 'ticket.transfer_accepted']);
});
