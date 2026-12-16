<?php

namespace App\Domain\Seating;

use Illuminate\Support\Facades\DB;

final class SeatAllocation
{
    /**
     * Validate the exact set of held seats while locking seat rows before holds.
     *
     * @param  list<int>  $holdIds
     * @return list<array{seat_id:int,hold_id:int}>
     */
    public function lock(int $eventId, int $userId, array $holdIds, ?int $reservationId = null): array
    {
        if ($holdIds === []) {
            return [];
        }
        $query = DB::table('seat_holds')->where(['event_id' => $eventId, 'user_id' => $userId, 'status' => 'held'])
            ->whereIn('id', $holdIds)->where('expires_at', '>', now());
        if ($reservationId !== null) {
            $query->where('reservation_id', $reservationId);
        }
        $holds = (clone $query)->orderBy('event_seat_id')->get(['id', 'event_seat_id']);
        if ($holds->count() !== count($holdIds) || $holds->pluck('event_seat_id')->unique()->count() !== count($holdIds)) {
            return [];
        }
        $seats = DB::table('event_seats')->where(['event_id' => $eventId, 'status' => 'available'])
            ->whereIn('id', $holds->pluck('event_seat_id'))->orderBy('id')->lockForUpdate()->pluck('id');
        $rechecked = $query->orderBy('event_seat_id')->lockForUpdate()->pluck('id');
        if ($seats->count() !== count($holdIds) || $rechecked->all() !== $holds->pluck('id')->all()) {
            return [];
        }

        return array_values($holds->map(fn ($hold) => ['seat_id' => (int) $hold->event_seat_id, 'hold_id' => (int) $hold->id])->all());
    }
}
