<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Order extends Model
{
    protected $fillable = ['organization_id', 'event_id', 'user_id', 'public_id', 'status', 'subtotal_minor', 'fee_minor', 'total_minor', 'currency', 'expires_at'];

    protected $casts = ['subtotal_minor' => 'integer', 'fee_minor' => 'integer', 'total_minor' => 'integer', 'expires_at' => 'datetime'];

    /** @return HasOne<PaymentIntent, $this> */
    public function payment(): HasOne
    {
        return $this->hasOne(PaymentIntent::class);
    }

    /** @return HasMany<OrderItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    /** @return HasMany<Ticket, $this> */
    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class);
    }
}
