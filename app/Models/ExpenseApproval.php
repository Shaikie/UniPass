<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ExpenseApproval extends Model
{
    protected $fillable = ['expense_id', 'approver_id', 'decision', 'note', 'decided_at'];

    protected $casts = ['decided_at' => 'datetime'];
}
