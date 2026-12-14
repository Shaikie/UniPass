<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Handover extends Model
{
    protected $fillable = ['organization_id', 'from_user_id', 'to_user_id', 'status', 'payload', 'accepted_at'];

    protected $casts = ['payload' => 'array', 'accepted_at' => 'datetime'];
}
