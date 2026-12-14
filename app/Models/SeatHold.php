<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SeatHold extends Model
{
    protected $fillable = ['event_id', 'event_seat_id', 'user_id', 'hold_key', 'status', 'expires_at'];

    protected $casts = ['expires_at' => 'datetime'];
}
