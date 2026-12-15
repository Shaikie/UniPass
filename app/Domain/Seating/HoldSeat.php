<?php

namespace App\Domain\Seating;

use App\Models\Event;
use App\Models\EventSeat;
use App\Models\SeatHold;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class HoldSeat
{
    public function execute(int $eventId, int $seatId, int $userId): SeatHold
    {
        $lock = Cache::lock('seat-hold:'.$eventId.':'.$seatId, 10);

        return $lock->block(5, function () use ($eventId, $seatId, $userId) {
            return DB::transaction(function () use ($eventId, $seatId, $userId) {
                $event = Event::query()->whereKey($eventId)->sharedLock()->firstOrFail();
                abort_unless(in_array($event->status, ['published', 'registration_open', 'ongoing'], true)
                    && $event->visibility !== 'private' && $event->ends_at->isFuture(), 409, 'Seat reservations are closed.');
                $seat = EventSeat::query()->where('event_id', $eventId)->where('seat_id', $seatId)->lockForUpdate()->firstOrFail();
                SeatHold::query()->where('event_seat_id', $seat->id)->where('status', 'held')->where('expires_at', '<=', now())->update(['status' => 'expired']);
                if ($seat->status !== 'available' || SeatHold::query()->where('event_seat_id', $seat->id)->where('status', 'held')->where('expires_at', '>', now())->exists()) {
                    abort(409, 'Seat is unavailable.');
                }

                return SeatHold::create(['event_id' => $eventId, 'event_seat_id' => $seat->id, 'user_id' => $userId, 'hold_key' => (string) Str::ulid(), 'status' => 'held', 'expires_at' => now()->addMinutes(10)]);
            });
        });
    }
}
