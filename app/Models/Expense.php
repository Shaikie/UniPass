<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Expense extends Model
{
    protected $fillable = ['organization_id', 'created_by', 'description', 'amount_minor', 'currency', 'status', 'required_approvals'];

    protected $casts = ['amount_minor' => 'integer', 'required_approvals' => 'integer'];

    /** @return HasMany<ExpenseApproval, $this> */
    public function approvals(): HasMany
    {
        return $this->hasMany(ExpenseApproval::class);
    }
}
