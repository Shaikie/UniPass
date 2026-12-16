<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Campaign extends Model
{
    protected $fillable = ['organization_id', 'fee_type', 'title', 'description', 'target_minor', 'fixed_amount_minor', 'currency', 'status', 'deadline', 'allow_anonymous'];

    protected $casts = ['target_minor' => 'integer', 'fixed_amount_minor' => 'integer', 'deadline' => 'datetime', 'allow_anonymous' => 'boolean'];

    /** @return HasMany<Contribution, $this> */
    public function contributions(): HasMany
    {
        return $this->hasMany(Contribution::class);
    }
}
