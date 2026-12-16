<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ExpenseApproval extends Model
{
    protected $fillable = ['expense_id', 'approver_id', 'decision', 'note', 'decided_at', 'stage'];

    protected $casts = ['decided_at' => 'datetime', 'stage' => 'integer'];
}
