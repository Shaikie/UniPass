<?php

use App\Domain\Organizations\OrganizationAuthorization;
use App\Domain\Organizations\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

it('requires an active tenant-specific scanner assignment', function () {
    DB::beginTransaction();
    try {
        $suffix = Str::uuid()->toString();
        $a = DB::table('organizations')->insertGetId(['name' => 'A', 'slug' => 'a-'.$suffix, 'type' => 'college', 'status' => 'active']);
        $b = DB::table('organizations')->insertGetId(['name' => 'B', 'slug' => 'b-'.$suffix, 'type' => 'college', 'status' => 'active']);
        $user = DB::table('users')->insertGetId(['name' => 'Scanner', 'email' => $suffix.'@example.test', 'password' => 'unused']);
        foreach ([$a, $b] as $org) {
            DB::table('memberships')->insert(['organization_id' => $org, 'user_id' => $user, 'status' => 'active']);
        }
        $permission = DB::table('permissions')->where('name', 'tickets.scan')->where('guard_name', 'web')->value('id');
        $permission ??= DB::table('permissions')->insertGetId(['name' => 'tickets.scan', 'guard_name' => 'web']);
        $role = DB::table('roles')->insertGetId(['organization_id' => $a, 'name' => 'scanner', 'guard_name' => 'web']);
        DB::table('role_has_permissions')->insert(['role_id' => $role, 'permission_id' => $permission]);
        $context = app(TenantContext::class);
        $auth = app(OrganizationAuthorization::class);
        $context->activate($a);
        expect($auth->allows($user, 'tickets.scan'))->toBeFalse();
        $assignment = DB::table('role_assignments')->insertGetId(['organization_id' => $a, 'user_id' => $user, 'role_id' => $role, 'starts_at' => now()->subMinute()]);
        expect($auth->allows($user, 'tickets.scan'))->toBeTrue();
        DB::table('roles')->where('id', $role)->update(['guard_name' => 'api']);
        expect($auth->allows($user, 'tickets.scan'))->toBeFalse();
        DB::table('roles')->where('id', $role)->update(['guard_name' => 'web']);
        expect($auth->allows($user, 'tickets.scan'))->toBeTrue();
        $context->activate($b);
        expect($auth->allows($user, 'tickets.scan'))->toBeFalse();
        $context->activate($a);
        DB::table('role_assignments')->where('id', $assignment)->update(['expires_at' => now()->subSecond()]);
        expect($auth->allows($user, 'tickets.scan'))->toBeFalse();
        DB::table('role_assignments')->where('id', $assignment)->update(['expires_at' => null, 'revoked_at' => now()]);
        expect($auth->allows($user, 'tickets.scan'))->toBeFalse();
    } finally {
        app(TenantContext::class)->clear();
        DB::rollBack();
    }
});
