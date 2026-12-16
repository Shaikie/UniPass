<?php

namespace App\Domain\Organizations;

use Illuminate\Support\Facades\DB;

final class FeatureFlags
{
    public function enabled(string $key): bool
    {
        return DB::table('feature_flags')->where('organization_id', app(TenantContext::class)->id())->where('key', $key)->where('enabled', true)->exists();
    }
}
