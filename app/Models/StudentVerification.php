<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StudentVerification extends Model
{
    protected $fillable = [
        'user_id', 'organization_id', 'institution', 'student_number', 'status', 'reviewed_by',
        'reviewed_at', 'review_note', 'metadata',
    ];

    protected function casts(): array
    {
        return ['reviewed_at' => 'datetime', 'metadata' => 'array', 'student_number' => 'encrypted'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
