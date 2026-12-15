<?php

namespace App\Domain\Ticketing;

use App\Domain\Fees\CheckoutFees;
use App\Domain\Fees\FeeEngine;
use App\Models\TicketCategory;
use Illuminate\Support\Facades\DB;

final class TicketPromotions
{
    public function __construct(private CheckoutFees $fees, private FeeEngine $engine) {}

    public function quote(TicketCategory $category, int $quantity, ?string $code, bool $lock = false): array
    {
        $event = $category->event;
        abort_unless($event && $event->visibility !== 'private' && $event->ends_at->isFuture()
            && in_array($event->status, ['published', 'registration_open', 'ongoing'], true)
            && $category->active && $quantity >= 1 && $quantity <= $category->per_order_limit, 409, 'Checkout unavailable.');
        $gross = $category->price_minor * $quantity;
        $discount = 0;
        $promo = null;
        if ($code !== null) {
            $promo = DB::table('ticket_promotions')->where([
                'organization_id' => $event->organization_id, 'event_id' => $event->id, 'code' => strtoupper($code), 'active' => true,
            ])->where('starts_at', '<=', now())->where('expires_at', '>', now())->when($lock, fn ($q) => $q->lockForUpdate())->first();
            abort_unless($promo, 409, 'This promotion is unavailable.');
            $uses = DB::table('ticket_promo_redemptions as r')->join('orders as o', function ($q) {
                $q->on('r.order_id', '=', 'o.id')->on('r.organization_id', '=', 'o.organization_id');
            })->where('r.organization_id', $event->organization_id)->where('r.ticket_promotion_id', $promo->id)
                ->where(fn ($q) => $q->whereIn('o.status', ['paid', 'refunded'])
                    ->orWhere(fn ($q) => $q->where('o.status', 'pending')->where('o.expires_at', '>', now())))
                ->limit((int) $promo->max_orders);
            // Locking read observes the latest committed redemptions even if another
            // transaction committed after this purchase's first consistent read.
            abort_if($uses->when($lock, fn ($q) => $q->lockForUpdate())->pluck('r.id')->count() >= $promo->max_orders, 409, 'This promotion is unavailable.');
            $discount = $this->engine->commission($gross, (int) $promo->basis_points, 0);
        }

        return [...$this->fees->quote($gross - $discount, $this->fees->settings((int) $event->organization_id, 'ticket', $event->fee_type)),
            'gross_minor' => $gross, 'discount_minor' => $discount, 'promo_id' => $promo?->id, 'currency' => $category->currency];
    }
}
