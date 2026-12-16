<?php

namespace App\Domain\Ticketing;

use App\Domain\Fees\CheckoutFees;
use App\Domain\Fees\FeeEngine;
use App\Models\Event;
use App\Models\TicketCategory;
use Illuminate\Support\Facades\DB;

final class TicketPromotions
{
    public function __construct(private CheckoutFees $fees, private FeeEngine $engine) {}

    /** @return array{principal_minor:int,fee_minor:int,total_minor:int,net_minor:int,payer:string,basis_points:int,minimum_minor:int,gross_minor:int,discount_minor:int,promo_id:int|null,currency:string} */
    public function quote(TicketCategory $category, int $quantity, ?string $code, bool $lock = false): array
    {
        $event = Event::query()->find($category->event_id);
        abort_unless($event && $event->visibility !== 'private' && $event->ends_at->isFuture()
            && in_array($event->status, ['published', 'registration_open', 'ongoing'], true)
            && $category->active && $quantity >= 1 && $quantity <= $category->per_order_limit, 409, __('Checkout unavailable.'));
        $gross = $category->price_minor * $quantity;
        $discount = 0;
        $promo = null;
        if ($code !== null) {
            $promo = DB::table('ticket_promotions')->where([
                'organization_id' => $event->organization_id, 'event_id' => $event->id, 'code' => strtoupper($code), 'active' => true,
            ])->where('starts_at', '<=', now())->where('expires_at', '>', now())->when($lock, fn ($q) => $q->lockForUpdate())->first();
            abort_unless($promo !== null, 409, __('This promotion is unavailable.'));
            $uses = DB::table('ticket_promo_redemptions as r')->join('orders as o', function ($q) {
                $q->on('r.order_id', '=', 'o.id')->on('r.organization_id', '=', 'o.organization_id');
            })->where('r.organization_id', $event->organization_id)->where('r.ticket_promotion_id', $promo->id)
                ->where(fn ($q) => $q->whereIn('o.status', ['paid', 'refunded'])
                    ->orWhere(fn ($q) => $q->where('o.status', 'pending')->where('o.expires_at', '>', now())))
                ->limit((int) $promo->max_orders);
            // Locking read observes the latest committed redemptions even if another
            // transaction committed after this purchase's first consistent read.
            $redemptions = $lock
                ? count($uses->lockForUpdate()->pluck('r.id')->all())
                : $uses->count('r.id');
            abort_if($redemptions >= $promo->max_orders, 409, __('This promotion is unavailable.'));
            $discount = $this->engine->commission($gross, (int) $promo->basis_points, 0);
        }

        return [...$this->fees->quote($gross - $discount, $this->fees->settings((int) $event->organization_id, 'ticket', $event->fee_type)),
            'gross_minor' => $gross, 'discount_minor' => $discount, 'promo_id' => $promo ? (int) $promo->id : null, 'currency' => $category->currency];
    }
}
