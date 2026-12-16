<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Checkin extends Model
{
    protected $fillable = ['organization_id', 'event_id', 'ticket_id', 'verifier_id', 'gate', 'result', 'offline_scan_id', 'token_fingerprint', 'scanned_at'];

    protected $casts = ['scanned_at' => 'datetime'];
}
