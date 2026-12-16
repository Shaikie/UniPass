<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Ticket extends Model
{
    protected $fillable = ['organization_id', 'event_id', 'order_id', 'user_id', 'public_id', 'secret_hash', 'status', 'used_at', 'used_gate'];

    protected $hidden = ['secret_hash'];

    protected $casts = ['used_at' => 'datetime'];
}
