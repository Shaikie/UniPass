<?php

namespace App\Domain\Organizations;

use App\Http\Controllers\MfaController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class OrganizationAuthorization
{
    public function forOrganization(int $organizationId, int $userId, string $permission): bool
    {
        $context = app(TenantContext::class);
        $context->activate($organizationId);
        try {
            return $this->allows($userId, $permission);
        } finally {
            $context->clear();
        }
    }

    public function allows(int $userId, string $permission): bool
    {
        $id = app(TenantContext::class)->id();
        if (app()->isProduction() || config('unipass.require_staff_mfa')) {
            $request = app(Request::class);
            $user = $request->user();
            if (! $request->hasSession() || ! $user || (int) $user->id !== $userId || ! $user->mfa_enabled_at ||
                (int) $request->session()->get(MfaController::RECENT) !== $userId) {
                return false;
            }
        }
        $now = now();

        return DB::table('role_assignments as a')
            ->join('memberships as m', function ($join) {
                $join->on('m.organization_id', '=', 'a.organization_id')->on('m.user_id', '=', 'a.user_id');
            })
            ->join('organizations as o', 'o.id', '=', 'a.organization_id')
            ->join('roles as r', function ($join) {
                $join->on('r.id', '=', 'a.role_id')->on('r.organization_id', '=', 'a.organization_id');
            })
            ->where('r.guard_name', 'web')
            ->join('role_has_permissions as rp', 'rp.role_id', '=', 'a.role_id')
            ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->leftJoin('leadership_terms as t', function ($join) {
                $join->on('t.id', '=', 'a.term_id')->on('t.organization_id', '=', 'a.organization_id');
            })
            ->where('a.organization_id', $id)->where('a.user_id', $userId)->where('m.status', 'active')->where('o.status', 'active')
            ->where('p.name', $permission)->where('p.guard_name', 'web')->whereNull('a.revoked_at')->where('a.starts_at', '<=', $now)
            ->where(fn ($q) => $q->whereNull('a.expires_at')->orWhere('a.expires_at', '>', $now))
            ->where(fn ($q) => $q->whereNull('a.term_id')->orWhere(fn ($q) => $q->where('t.starts_at', '<=', $now)->where('t.expires_at', '>', $now)))
            ->exists();
    }
}
