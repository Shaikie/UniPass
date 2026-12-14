<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PaymentIntent extends Model
{
    protected $fillable = ['organization_id', 'order_id', 'contribution_id', 'idempotency_key', 'provider', 'provider_reference', 'status', 'amount_minor', 'fee_minor', 'provider_cost_minor', 'net_minor', 'currency', 'metadata', 'expires_at', 'confirmed_at'];

    protected $casts = ['amount_minor' => 'integer', 'fee_minor' => 'integer', 'provider_cost_minor' => 'integer', 'net_minor' => 'integer', 'metadata' => 'array', 'expires_at' => 'datetime', 'confirmed_at' => 'datetime'];
}
