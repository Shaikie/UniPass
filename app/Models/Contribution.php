<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Contribution extends Model
{
    protected $fillable = ['organization_id', 'campaign_id', 'user_id', 'amount_minor', 'currency', 'status', 'anonymous', 'public_id'];

    protected $casts = ['amount_minor' => 'integer', 'anonymous' => 'boolean'];
}
