<?php

namespace App\Domain\Ticketing;

use App\Domain\Audit\AuditRecorder;
use App\Models\Event;
use App\Models\Reservation;
use App\Models\TicketCategory;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class TicketWaitlist
{
    public static function active(int $categoryId, int $organizationId): Builder
    {
        return self::queue($organizationId)->where('ticket_category_id', $categoryId);
    }

    public static function assignedPriority(Event $event): Builder
    {
        $now = now();

        return self::queue($event->organization_id)->whereIn('ticket_category_id', fn (Builder $query) => $query
            ->select('c.id')->from('ticket_categories as c')->where('c.event_id', $event->id)->where('c.active', true)
            ->where(fn (Builder $q) => $q->whereNull('c.sales_start')->orWhere('c.sales_start', '<=', $now))
            ->where(fn (Builder $q) => $q->whereNull('c.sales_end')->orWhere('c.sales_end', '>', $now))
            ->whereRaw("c.inventory > c.sold + COALESCE((SELECT SUM(r.quantity) FROM reservations r WHERE r.ticket_category_id = c.id AND r.status IN ('held', 'payment_held') AND r.expires_at > ?), 0)", [$now]))
            ->where('quantity', 1)->orderBy('id');
    }

    private static function queue(int $organizationId): Builder
    {
        return DB::table('ticket_waitlist')->where('organization_id', $organizationId)
            ->where('status', 'queued')->where('expires_at', '>', now())
            ->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('memberships as m')->where('m.status', 'active')
                ->whereColumn('m.organization_id', 'ticket_waitlist.organization_id')->whereColumn('m.user_id', 'ticket_waitlist.user_id'));
    }

    /** @return array{status:string,position?:int|null,quantity?:int|null,expires_at?:Carbon|null} */
    public function execute(int $userId, TicketCategory $category, string $operation, int $quantity = 1): array
    {
        return DB::transaction(function () use ($userId, $category, $operation, $quantity) {
            // Serialize assigned seat claims with ordinary seat holds.
            $event = Event::query()->whereKey($category->event_id)->lockForUpdate()->first();
            $category = TicketCategory::query()->whereKey($category->id)->lockForUpdate()->firstOrFail();
            abort_unless($event && DB::table('memberships')->where([
                'organization_id' => $event->organization_id, 'user_id' => $userId, 'status' => 'active',
            ])->exists(), 403);
            $queue = self::active($category->id, $event->organization_id);
            $entry = (clone $queue)->where('user_id', $userId)->first();
            if ($operation === 'status') {
                return ['status' => $entry ? 'queued' : 'not_queued', 'position' => $entry ? (clone $queue)->where('id', '<=', $entry->id)->count() : null, 'quantity' => $entry ? (int) $entry->quantity : null];
            }
            if ($operation === 'leave') {
                if ($entry) {
                    $this->transition($entry, 'left');
                }

                return ['status' => 'not_queued'];
            }
            abort_unless($event->visibility !== 'private' && $event->ends_at->isFuture()
                && in_array($event->status, ['published', 'registration_open', 'ongoing'], true) && $category->active
                && (! $category->sales_start || ! now()->isBefore($category->sales_start))
                && (! $category->sales_end || now()->isBefore($category->sales_end)), 409, 'This event is not accepting waitlist requests.');
            $held = (int) DB::table('reservations')->where('ticket_category_id', $category->id)
                ->whereIn('status', ['held', 'payment_held'])->where('expires_at', '>', now())->sum('quantity');
            $available = $category->inventory - $category->sold - $held;
            $assigned = $event->eventSeats()->exists();
            $seats = DB::table('event_seats as es')->where('es.event_id', $event->id)->where('es.status', 'available')
                ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('seat_holds as h')->whereColumn('h.event_seat_id', 'es.id')
                    ->where('h.status', 'held')->where('h.expires_at', '>', now()));
            $priority = $assigned ? self::assignedPriority($event) : (clone $queue)->orderBy('id');
            if ($operation === 'join') {
                abort_unless($quantity >= 1 && $quantity <= min($category->inventory, $category->per_order_limit), 422, 'Invalid group size.');
                abort_if($assigned && $quantity !== 1, 422, 'Assigned-seat waitlists are for one ticket.');
                if ($entry) {
                    abort_unless((int) $entry->quantity === $quantity, 409, 'Leave the waitlist before changing group size.');
                } else {
                    abort_if($available >= $quantity && (! $assigned || (clone $seats)->exists()) && ! (clone $priority)->exists(), 409, 'Tickets are available. Use checkout instead.');
                    $id = DB::table('ticket_waitlist')->insertGetId([
                        'organization_id' => $event->organization_id, 'ticket_category_id' => $category->id, 'user_id' => $userId,
                        'quantity' => $quantity, 'status' => 'queued', 'expires_at' => now()->addDay()->min($category->sales_end ?? $event->ends_at)->min($event->ends_at),
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                    $entry = (clone $queue)->where('id', $id)->first();
                    abort_unless($entry !== null, 409, 'This queue has closed.');
                    $this->audit($entry, 'joined');
                }

                return ['status' => 'queued', 'position' => (clone $queue)->where('id', '<=', $entry->id)->count(), 'quantity' => (int) $entry->quantity];
            }
            abort_unless($operation === 'claim' && $entry && (int) $priority->value('id') === (int) $entry->id
                && $entry->quantity <= $available && $entry->quantity <= $category->per_order_limit, 409, 'Your full group is not next in line or stock is unavailable.');
            $seat = $assigned ? $seats->orderBy('es.id')->lockForUpdate()->first(['es.id']) : null;
            abort_if($assigned && ($seat === null || DB::table('seat_holds')->where(['event_seat_id' => $seat->id, 'status' => 'held'])
                ->where('expires_at', '>', now())->lockForUpdate()->first(['id']) !== null), 409, 'No assigned seat is available yet.');
            $reservation = Reservation::create([
                'organization_id' => $event->organization_id, 'event_id' => $event->id, 'ticket_category_id' => $category->id,
                'user_id' => $userId, 'status' => 'held', 'quantity' => $entry->quantity, 'hold_key' => (string) Str::ulid(),
                'expires_at' => now()->addMinutes(10)->min($category->sales_end ?? $event->ends_at)->min($event->ends_at),
            ]);
            if ($seat !== null) {
                DB::table('seat_holds')->insert([
                    'event_id' => $event->id, 'event_seat_id' => $seat->id, 'user_id' => $userId,
                    'hold_key' => (string) Str::ulid(), 'status' => 'held', 'expires_at' => $reservation->expires_at,
                    'reservation_id' => $reservation->id, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            $this->transition($entry, 'claimed');

            return ['status' => 'claimed', 'expires_at' => $reservation->expires_at];
        }, 3);
    }

    private function transition(\stdClass $entry, string $status): void
    {
        DB::table('ticket_waitlist')->where(['id' => $entry->id, 'organization_id' => $entry->organization_id, 'status' => 'queued'])
            ->update(['status' => $status, 'updated_at' => now()]);
        $this->audit($entry, $status);
    }

    private function audit(\stdClass $entry, string $action): void
    {
        app(AuditRecorder::class)->record('ticket_waitlist.'.$action, 'ticket_waitlist', $entry->id, null,
            ['ticket_category_id' => $entry->ticket_category_id, 'quantity' => $entry->quantity], (int) $entry->organization_id);
    }
}
