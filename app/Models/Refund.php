<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Refund extends Model
{
    protected $fillable = ['organization_id', 'payment_intent_id', 'amount_minor', 'currency', 'status', 'requested_by', 'approved_by', 'decided_at', 'request_key', 'provider_reference', 'ticket_codes'];

    protected $casts = ['amount_minor' => 'integer', 'decided_at' => 'datetime', 'ticket_codes' => 'array'];
}
