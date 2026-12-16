<?php

namespace App\Domain\Ticketing;

use App\Models\Event;
use App\Models\Reservation;
use App\Models\TicketCategory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class HoldTickets
{
    public function execute(int $userId, TicketCategory $category, int $quantity): Reservation
    {
        if ($quantity < 1 || $quantity > $category->per_order_limit) {
            throw new \InvalidArgumentException('Invalid reservation quantity.');
        }
        $lock = Cache::lock('ticket-hold:'.$category->id, 10);

        return $lock->block(5, function () use ($userId, $category, $quantity) {
            return DB::transaction(function () use ($userId, $category, $quantity) {
                $category = TicketCategory::query()->whereKey($category->id)->lockForUpdate()->firstOrFail();
                $event = Event::query()->find($category->event_id);
                abort_unless($event && $event->visibility !== 'private' && $event->ends_at->isFuture() && in_array($event->status, ['published', 'registration_open'], true), 409, __('This event is not accepting reservations.'));
                abort_if(TicketWaitlist::active($category->id, $event->organization_id)->exists(), 409, __('This category is serving its waitlist first.'));
                abort_if($event->eventSeats()->exists(), 422, __('Choose an assigned seat instead.'));
                DB::table('reservations')->where('ticket_category_id', $category->id)->whereIn('status', ['held', 'payment_held'])->where('expires_at', '<=', now())->update(['status' => 'expired', 'updated_at' => now()]);
                $held = (int) DB::table('reservations')->where('ticket_category_id', $category->id)->whereIn('status', ['held', 'payment_held'])->where('expires_at', '>', now())->sum('quantity');
                abort_if(! $category->active || ($category->sales_start && now()->isBefore($category->sales_start)) || ($category->sales_end && ! now()->isBefore($category->sales_end)) || $category->sold + $held + $quantity > $category->inventory, 409, __('Tickets are unavailable.'));

                return Reservation::create(['organization_id' => $event->organization_id, 'event_id' => $event->id, 'ticket_category_id' => $category->id, 'user_id' => $userId, 'status' => 'held', 'quantity' => $quantity, 'hold_key' => (string) Str::ulid(), 'expires_at' => now()->addMinutes(10)]);
            });
        });
    }
}
