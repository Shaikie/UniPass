<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class AcademicProfile extends Model
{
    protected $fillable = ['user_id', 'programme', 'study_year'];

    protected $hidden = ['user_id', 'programme', 'study_year'];

    protected $casts = ['programme' => 'encrypted', 'study_year' => 'encrypted'];

    /** @return array{programme:string|null, study_year:int|null} */
    public static function details(int $userId): array
    {
        $profile = self::query()->where('user_id', $userId)->first();

        return [
            'programme' => $profile?->programme,
            'study_year' => $profile?->study_year === null ? null : (int) $profile->study_year,
        ];
    }
}
