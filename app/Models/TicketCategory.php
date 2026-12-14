<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TicketCategory extends Model
{
    protected $fillable = ['event_id', 'name', 'price_minor', 'currency', 'inventory', 'sold', 'per_order_limit', 'sales_start', 'sales_end', 'active'];

    protected $casts = ['price_minor' => 'integer', 'inventory' => 'integer', 'sold' => 'integer', 'per_order_limit' => 'integer', 'sales_start' => 'datetime', 'sales_end' => 'datetime', 'active' => 'boolean'];

    public function event()
    {
        return $this->belongsTo(Event::class);
    }
}
