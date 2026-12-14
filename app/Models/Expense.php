<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Expense extends Model
{
    protected $fillable = ['organization_id', 'created_by', 'description', 'amount_minor', 'currency', 'status'];

    protected $casts = ['amount_minor' => 'integer'];
}
