<?php

namespace App\Domain\Organizations;

use App\Domain\Audit\AuditRecorder;
use Illuminate\Support\Facades\DB;

final class PilotRoles
{
    public const PERMISSIONS = [
        'organization-admin' => ['staff.manage', 'marketplace.moderate'],
        'market-moderator' => ['marketplace.moderate'],
        'organizer' => ['events.manage', 'campaigns.manage', 'handovers.manage'],
        'student-reviewer' => ['students.review'],
        'scanner' => ['tickets.scan'],
        'finance' => ['finance.view', 'expenses.request'],
        'finance-approver' => ['finance.view', 'expenses.decide', 'refunds.decide'],
    ];

    public static function grant(int $organization, int $user, string $role, ?int $termId = null): int
    {
        return DB::transaction(function () use ($organization, $user, $role, $termId) {
            if (! DB::table('organizations')->where('id', $organization)->where('status', 'active')->lockForUpdate()->first()) {
                throw new \InvalidArgumentException('Use an active organization.');
            }
            $membership = DB::table('memberships')->where('organization_id', $organization)->where('user_id', $user)
                ->where('status', 'active')->lockForUpdate()->first();

            if (! $membership || ! array_key_exists($role, self::PERMISSIONS)) {
                throw new \InvalidArgumentException('An active membership and a supported role are required.');
            }

            $term = $termId === null ? null : DB::table('leadership_terms')->where([
                'organization_id' => $organization, 'id' => $termId,
            ])->where('expires_at', '>', now())->first();
            if ($termId !== null && ! $term) {
                throw new \InvalidArgumentException('Select a current or future term in this organization.');
            }

            DB::table('roles')->insertOrIgnore(['organization_id' => $organization, 'name' => $role, 'guard_name' => 'web']);
            $roleId = DB::table('roles')->where(['organization_id' => $organization, 'name' => $role, 'guard_name' => 'web'])->value('id');

            foreach (self::PERMISSIONS[$role] as $permission) {
                DB::table('permissions')->insertOrIgnore(['name' => $permission, 'guard_name' => 'web']);
                $permissionId = DB::table('permissions')->where(['name' => $permission, 'guard_name' => 'web'])->value('id');
                DB::table('role_has_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionId]);
            }

            $existing = DB::table('role_assignments')->where([
                'organization_id' => $organization, 'user_id' => $user, 'role_id' => $roleId, 'term_id' => $termId,
            ])->whereNull('revoked_at')->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->value('id');
            if ($existing) {
                return (int) $existing;
            }

            app(Entitlements::class)->authorizeStaffSeat($organization, $user, $term->starts_at ?? now(), $term->expires_at ?? null);
            $data = [
                'organization_id' => $organization, 'user_id' => $user, 'role_id' => $roleId,
                'term_id' => $termId, 'starts_at' => $term->starts_at ?? now(),
                'expires_at' => $term->expires_at ?? null, 'created_at' => now(), 'updated_at' => now(),
            ];
            $id = (int) DB::table('role_assignments')->insertGetId($data);
            app(AuditRecorder::class)->record('staff.assigned', 'role_assignment', $id, null, [
                'role' => $role, 'user_id' => $user, 'term_id' => $termId,
            ], $organization);

            return $id;
        });
    }
}
