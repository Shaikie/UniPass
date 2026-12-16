<?php

namespace App\Domain\Audit;

use App\Domain\Organizations\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class AuditRecorder
{
    /**
     * @param  array<array-key, mixed>|null  $before
     * @param  array<array-key, mixed>|null  $after
     */
    public function record(string $action, string $entityType, string|int|null $entityId = null, ?array $before = null, ?array $after = null, ?int $organizationId = null): void
    {
        $request = app()->bound('request') ? app(Request::class) : null;
        if ($organizationId === null && app()->bound(TenantContext::class)) {
            try {
                $organizationId = app(TenantContext::class)->id();
            } catch (\Throwable) {
            }
        }
        DB::table('audit_logs')->insert([
            'organization_id' => $organizationId,
            'actor_id' => auth()->id(),
            'action' => $action,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'ip' => $request?->ip(),
            'user_agent' => $request?->userAgent(),
            'before' => $before ? json_encode($before) : null,
            'after' => $after ? json_encode($after) : null,
            'created_at' => now(),
        ]);
    }
}
