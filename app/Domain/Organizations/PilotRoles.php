<?php

namespace App\Domain\Organizations;

use Illuminate\Support\Facades\DB;

final class PilotRoles
{
    public const PERMISSIONS = [
        'organizer' => ['events.manage', 'campaigns.manage', 'handovers.manage'],
        'student-reviewer' => ['students.review'],
        'scanner' => ['tickets.scan'],
        'finance' => ['finance.view', 'expenses.request'],
        'finance-approver' => ['finance.view', 'expenses.decide'],
    ];

    public static function grant(int $organization, int $user, string $role): void
    {
        DB::transaction(function () use ($organization, $user, $role) {
            $membership = DB::table('memberships')->where('organization_id', $organization)->where('user_id', $user)
                ->where('status', 'active')->lockForUpdate()->first();

            if (! $membership || ! array_key_exists($role, self::PERMISSIONS)) {
                throw new \InvalidArgumentException('An active membership and a supported role are required.');
            }

            DB::table('roles')->insertOrIgnore(['organization_id' => $organization, 'name' => $role, 'guard_name' => 'web']);
            $roleId = DB::table('roles')->where(['organization_id' => $organization, 'name' => $role, 'guard_name' => 'web'])->value('id');

            foreach (self::PERMISSIONS[$role] as $permission) {
                DB::table('permissions')->insertOrIgnore(['name' => $permission, 'guard_name' => 'web']);
                $permissionId = DB::table('permissions')->where(['name' => $permission, 'guard_name' => 'web'])->value('id');
                DB::table('role_has_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionId]);
            }

            $active = DB::table('role_assignments')->where([
                'organization_id' => $organization, 'user_id' => $user, 'role_id' => $roleId,
            ])->whereNull('revoked_at')->whereNull('expires_at')->whereNull('term_id')->exists();
            if (! $active) {
                DB::table('role_assignments')->insert([
                    'organization_id' => $organization, 'user_id' => $user, 'role_id' => $roleId, 'starts_at' => now(),
                ]);
            }
        });
    }
}
