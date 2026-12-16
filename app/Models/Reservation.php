<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Reservation extends Model
{
    protected $fillable = ['organization_id', 'event_id', 'ticket_category_id', 'user_id', 'status', 'quantity', 'hold_key', 'expires_at'];

    protected $casts = ['quantity' => 'integer', 'expires_at' => 'datetime'];
}
