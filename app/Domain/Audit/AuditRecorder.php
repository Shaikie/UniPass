<?php
namespace App\Domain\Audit;

use App\Domain\Organizations\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;

final class AuditRecorder
{
    public function record(string $action, string $entityType, string|int|null $entityId = null, ?array $before = null, ?array $after = null): void
    {
        $request = app()->bound('request') ? app(Request::class) : null;
        $organizationId = null;
        if (app()->bound(TenantContext::class)) {
            try { $organizationId = app(TenantContext::class)->id(); } catch (\Throwable) { }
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
