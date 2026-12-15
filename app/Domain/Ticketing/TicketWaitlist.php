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
        return DB::table('ticket_waitlist')->where('ticket_category_id', $categoryId)->where('organization_id', $organizationId)
            ->where('status', 'queued')->where('expires_at', '>', now())
            ->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('memberships as m')->where('m.status', 'active')
                ->whereColumn('m.organization_id', 'ticket_waitlist.organization_id')->whereColumn('m.user_id', 'ticket_waitlist.user_id'));
    }

    /** @return array{status:string,position?:int|null,quantity?:int|null,expires_at?:Carbon|null} */
    public function execute(int $userId, TicketCategory $category, string $operation, int $quantity = 1): array
    {
        return DB::transaction(function () use ($userId, $category, $operation, $quantity) {
            $category = TicketCategory::query()->whereKey($category->id)->lockForUpdate()->firstOrFail();
            $event = Event::query()->find($category->event_id);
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
            abort_unless($event->visibility !== 'private' && ! $event->eventSeats()->exists() && $event->ends_at->isFuture()
                && in_array($event->status, ['published', 'registration_open', 'ongoing'], true) && $category->active
                && (! $category->sales_start || ! now()->isBefore($category->sales_start))
                && (! $category->sales_end || now()->isBefore($category->sales_end)), 409, 'This event is not accepting waitlist requests.');
            $held = (int) DB::table('reservations')->where('ticket_category_id', $category->id)
                ->whereIn('status', ['held', 'payment_held'])->where('expires_at', '>', now())->sum('quantity');
            $available = $category->inventory - $category->sold - $held;
            if ($operation === 'join') {
                abort_unless($quantity >= 1 && $quantity <= min($category->inventory, $category->per_order_limit), 422, 'Invalid group size.');
                if ($entry) {
                    abort_unless((int) $entry->quantity === $quantity, 409, 'Leave the waitlist before changing group size.');
                } else {
                    abort_if($available >= $quantity && ! (clone $queue)->exists(), 409, 'Tickets are available. Use checkout instead.');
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
            abort_unless($operation === 'claim' && $entry && (int) $queue->orderBy('id')->value('id') === (int) $entry->id
                && $entry->quantity <= $available && $entry->quantity <= $category->per_order_limit, 409, 'Your full group is not next in line or stock is unavailable.');
            $reservation = Reservation::create([
                'organization_id' => $event->organization_id, 'event_id' => $event->id, 'ticket_category_id' => $category->id,
                'user_id' => $userId, 'status' => 'held', 'quantity' => $entry->quantity, 'hold_key' => (string) Str::ulid(),
                'expires_at' => now()->addMinutes(10)->min($category->sales_end ?? $event->ends_at)->min($event->ends_at),
            ]);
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
