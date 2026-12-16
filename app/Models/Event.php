<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Event extends Model
{
    protected $fillable = ['organization_id', 'fee_type', 'title', 'slug', 'description', 'status', 'visibility', 'allow_guests', 'venue', 'starts_at', 'ends_at', 'capacity', 'currency'];

    protected $hidden = ['cover_path', 'cover_mime'];

    protected $appends = ['cover_available'];

    public function getCoverAvailableAttribute(): bool
    {
        return (bool) $this->cover_path;
    }

    protected $casts = ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'capacity' => 'integer', 'attendance_certificates' => 'boolean', 'allow_guests' => 'boolean'];

    /** @return HasMany<TicketCategory, $this> */
    public function ticketCategories(): HasMany
    {
        return $this->hasMany(TicketCategory::class);
    }

    /** @return HasMany<EventSeat, $this> */
    public function eventSeats(): HasMany
    {
        return $this->hasMany(EventSeat::class);
    }

    /** @return HasMany<Ticket, $this> */
    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class);
    }
}
