<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderItem extends Model
{
    protected $fillable = ['order_id', 'ticket_category_id', 'quantity', 'unit_price_minor', 'total_minor'];

    protected $casts = ['quantity' => 'integer', 'unit_price_minor' => 'integer', 'total_minor' => 'integer'];
}
