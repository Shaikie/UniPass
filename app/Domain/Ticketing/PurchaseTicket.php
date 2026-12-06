<?php
namespace App\Domain\Ticketing;

use App\Domain\Fees\FeeEngine;
use App\Domain\Checkin\TicketToken;
use App\Domain\Ledger\PostLedgerTransaction;
use App\Domain\Payments\SandboxGateway;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PaymentIntent;
use App\Models\Ticket;
use App\Models\TicketCategory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PurchaseTicket
{
    public function __construct(private FeeEngine $fees, private SandboxGateway $gateway, private PostLedgerTransaction $ledger, private TicketToken $tokens) {}

    public function execute(int $userId, TicketCategory $category, int $quantity, string $idempotencyKey): Order
    {
        if ($quantity < 1 || $quantity > $category->per_order_limit) throw new \InvalidArgumentException('Invalid quantity.');
        return DB::transaction(function () use ($userId, $category, $quantity, $idempotencyKey) {
            $existing = PaymentIntent::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($existing?->order_id) return Order::query()->with(['items','tickets'])->findOrFail($existing->order_id);
            $category = TicketCategory::query()->whereKey($category->id)->lockForUpdate()->firstOrFail();
            $event = $category->event;
            if (!$event || !in_array($event->status, ['published', 'registration_open', 'ongoing'], true)) throw new \RuntimeException('This event is not accepting ticket purchases.');
            DB::table('reservations')->where('ticket_category_id',$category->id)->where('status','held')->where('expires_at','<=',now())->update(['status'=>'expired','updated_at'=>now()]);
            $held = (int) DB::table('reservations')->where('ticket_category_id',$category->id)->where('status','held')->where('expires_at','>',now())->sum('quantity');
            if (!$category->active || ($category->sales_start && now()->isBefore($category->sales_start)) || ($category->sales_end && now()->isAfter($category->sales_end)) || $category->sold + $held + $quantity > $category->inventory) throw new \RuntimeException('Tickets are unavailable.');
            $subtotal = $category->price_minor * $quantity;
            $fee = $this->fees->commission($subtotal, 500);
            $order = Order::create(['organization_id'=>$event->organization_id,'event_id'=>$event->id,'user_id'=>$userId,'public_id'=>(string) Str::ulid(),'status'=>'paid','subtotal_minor'=>$subtotal,'fee_minor'=>$fee,'total_minor'=>$subtotal+$fee,'currency'=>$category->currency]);
            OrderItem::create(['order_id'=>$order->id,'ticket_category_id'=>$category->id,'quantity'=>$quantity,'unit_price_minor'=>$category->price_minor,'total_minor'=>$subtotal]);
            $payment = PaymentIntent::create(['organization_id'=>$event->organization_id,'order_id'=>$order->id,'idempotency_key'=>$idempotencyKey,'provider'=>'sandbox','status'=>'pending','amount_minor'=>$order->total_minor,'fee_minor'=>$fee,'net_minor'=>$subtotal,'currency'=>$category->currency]);
            $result = $this->gateway->initiate($payment->amount_minor, $payment->currency, $idempotencyKey);
            $payment->update(['provider_reference'=>$result['reference'],'status'=>'confirmed']);
            $cash = (int) DB::table('ledger_accounts')->where(['organization_id'=>$event->organization_id,'code'=>'CASH_CLEARING'])->value('id');
            $organizer = (int) DB::table('ledger_accounts')->where(['organization_id'=>$event->organization_id,'code'=>'ORGANIZER_FUNDS'])->value('id');
            $revenue = (int) DB::table('ledger_accounts')->where(['organization_id'=>$event->organization_id,'code'=>'PLATFORM_REVENUE'])->value('id');
            if ($cash && $organizer) $this->ledger->execute($event->organization_id, 'Ticket payment '.$order->public_id, $cash, $organizer, $order->subtotal_minor, $order->currency);
            if ($cash && $revenue && $order->fee_minor > 0) $this->ledger->execute($event->organization_id, 'Platform fee '.$order->public_id, $cash, $revenue, $order->fee_minor, $order->currency);
            $category->increment('sold', $quantity);
            for ($i=0; $i<$quantity; $i++) {
                $publicId = (string) Str::ulid();
                Ticket::create(['organization_id'=>$event->organization_id,'event_id'=>$event->id,'order_id'=>$order->id,'user_id'=>$userId,'public_id'=>$publicId,'secret_hash'=>hash('sha256', $this->tokens->issue($publicId)),'status'=>'valid']);
            }
            return $order->fresh(['items','tickets']);
        });
    }
}
