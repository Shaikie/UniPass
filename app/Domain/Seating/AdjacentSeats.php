<?php

namespace App\Domain\Seating;

use Illuminate\Support\Facades\DB;

final class AdjacentSeats
{
    /** @return list<int> */
    public function find(int $eventId, int $quantity, bool $onlyAvailable): array
    {
        $query = DB::table('event_seats as es')->join('seats as s', 's.id', '=', 'es.seat_id')
            ->where(['es.event_id' => $eventId, 's.active' => true]);
        if ($onlyAvailable) {
            $query->where('es.status', 'available')->whereNotExists(fn ($q) => $q->selectRaw('1')->from('seat_holds as h')
                ->whereColumn('h.event_seat_id', 'es.id')->where('h.status', 'held')->where('h.expires_at', '>', now()));
        }
        if ($quantity === 1) {
            $id = $query->orderBy('es.id')->value('es.id');

            return $id === null ? [] : [(int) $id];
        }

        $rows = $query->whereNotNull('s.row_code')->whereNotNull('s.row_position')
            ->orderBy('s.venue_layout_id')->orderBy('s.row_code')->orderBy('s.row_position')
            ->get(['es.id', 's.venue_layout_id', 's.row_code', 's.row_position']);
        $run = [];
        $rowKey = null;
        $last = 0;
        foreach ($rows as $seat) {
            $key = $seat->venue_layout_id.':'.$seat->row_code;
            $position = (int) $seat->row_position;
            if ($key !== $rowKey || $position !== $last + 1) {
                $run = [];
            }
            $run[] = (int) $seat->id;
            if (count($run) === $quantity) {
                return $run;
            }
            $rowKey = $key;
            $last = $position;
        }

        return [];
    }

    /**
     * Call within the event transaction, before inserting new holds.
     *
     * @param  list<int>  $ids
     */
    public function lockAvailable(int $eventId, array $ids): bool
    {
        $locked = DB::table('event_seats')->where(['event_id' => $eventId, 'status' => 'available'])
            ->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->pluck('id');
        if ($locked->count() !== count($ids)) {
            return false;
        }

        return DB::table('seat_holds')->where('event_id', $eventId)->whereIn('event_seat_id', $ids)
            ->where('status', 'held')->where('expires_at', '>', now())->orderBy('event_seat_id')->lockForUpdate()->first(['id']) === null;
    }
}
