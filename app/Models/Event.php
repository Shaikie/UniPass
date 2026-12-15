<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Event extends Model
{
    protected $fillable = ['organization_id', 'fee_type', 'title', 'slug', 'description', 'status', 'visibility', 'venue', 'starts_at', 'ends_at', 'capacity', 'currency'];

    protected $casts = ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'capacity' => 'integer', 'attendance_certificates' => 'boolean'];

    public function ticketCategories(): HasMany
    {
        return $this->hasMany(TicketCategory::class);
    }

    public function eventSeats(): HasMany
    {
        return $this->hasMany(EventSeat::class);
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class);
    }
}
