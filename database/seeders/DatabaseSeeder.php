<?php

namespace Database\Seeders;

use App\Domain\Organizations\PilotRoles;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing']) || ! config('unipass.demo_seed')) {
            return;
        }
        $now = now();
        DB::table('organizations')->updateOrInsert(['slug' => 'udsm'], ['name' => 'University of Dar es Salaam', 'type' => 'university', 'status' => 'active', 'updated_at' => $now, 'created_at' => $now]);
        $universityId = (int) DB::table('organizations')->where('slug', 'udsm')->value('id');
        DB::table('organizations')->updateOrInsert(['slug' => 'coict'], ['name' => 'CoICT', 'type' => 'college', 'parent_id' => $universityId, 'status' => 'active', 'updated_at' => $now, 'created_at' => $now]);
        $coictId = (int) DB::table('organizations')->where('slug', 'coict')->value('id');

        DB::table('users')->insertOrIgnore(['email' => 'demo@unipass.test', 'name' => 'UniPass Demo', 'password' => Hash::make('ChangeMe123!'), 'email_verified_at' => $now, 'updated_at' => $now, 'created_at' => $now]);
        $userId = (int) DB::table('users')->where('email', 'demo@unipass.test')->value('id');
        DB::table('memberships')->updateOrInsert(['organization_id' => $coictId, 'user_id' => $userId], ['status' => 'active', 'updated_at' => $now, 'created_at' => $now]);
        // Provision the tenant scanner role without granting it to ordinary members.
        DB::table('permissions')->updateOrInsert(['name' => 'tickets.scan', 'guard_name' => 'web'], ['updated_at' => $now]);
        $permissionId = (int) DB::table('permissions')->where(['name' => 'tickets.scan', 'guard_name' => 'web'])->value('id');
        DB::table('roles')->updateOrInsert(['organization_id' => $coictId, 'name' => 'scanner', 'guard_name' => 'web'], ['updated_at' => $now]);
        $scannerRoleId = (int) DB::table('roles')->where(['organization_id' => $coictId, 'name' => 'scanner', 'guard_name' => 'web'])->value('id');
        DB::table('role_has_permissions')->insertOrIgnore(['role_id' => $scannerRoleId, 'permission_id' => $permissionId]);
        foreach ([['CASH_CLEARING', 'Provider clearing', 'asset'], ['ORGANIZER_FUNDS', 'Organizer funds', 'liability'], ['PLATFORM_REVENUE', 'Platform commission revenue', 'revenue']] as [$code,$name,$type]) {
            DB::table('ledger_accounts')->updateOrInsert(['organization_id' => $coictId, 'code' => $code], ['name' => $name, 'type' => $type, 'currency' => 'TZS', 'updated_at' => $now, 'created_at' => $now]);
        }
        DB::table('plans')->updateOrInsert(['code' => 'payg'], ['name' => 'Pay as you go', 'features' => json_encode(['admin_seats' => 5, 'sms_quota' => 0, 'branding' => true]), 'active' => true, 'updated_at' => $now, 'created_at' => $now]);
        $paygId = (int) DB::table('plans')->where('code', 'payg')->value('id');
        DB::table('subscriptions')->updateOrInsert(['organization_id' => $coictId, 'plan_id' => $paygId], ['status' => 'active', 'starts_at' => $now, 'updated_at' => $now, 'created_at' => $now]);

        $operators = [
            'organizer' => ['organizer@unipass.test', 'Demo Organizer'],
            'student-reviewer' => ['reviewer@unipass.test', 'Demo Student Reviewer'],
            'scanner' => ['scanner@unipass.test', 'Demo Gate Scanner'],
            'finance' => ['finance@unipass.test', 'Demo Finance Clerk'],
            'finance-approver' => ['approver@unipass.test', 'Demo Finance Approver'],
        ];
        foreach ($operators as $role => [$email, $name]) {
            DB::table('users')->insertOrIgnore(['email' => $email, 'name' => $name, 'password' => Hash::make('ChangeMe123!'), 'email_verified_at' => $now, 'updated_at' => $now, 'created_at' => $now]);
            $operator = (int) DB::table('users')->where('email', $email)->value('id');
            DB::table('memberships')->updateOrInsert(['organization_id' => $coictId, 'user_id' => $operator], ['status' => 'active', 'updated_at' => $now, 'created_at' => $now]);
            PilotRoles::grant($coictId, $operator, $role);
        }

        $eventId = DB::table('events')->where(['organization_id' => $coictId, 'slug' => 'coict-innovation-week'])->value('id');
        if (! $eventId) {
            $operators = [
                'organizer' => ['organizer@unipass.test', 'Demo Organizer'],
                'student-reviewer' => ['reviewer@unipass.test', 'Demo Student Reviewer'],
                'scanner' => ['scanner@unipass.test', 'Demo Gate Scanner'],
                'finance' => ['finance@unipass.test', 'Demo Finance Clerk'],
                'finance-approver' => ['approver@unipass.test', 'Demo Finance Approver'],
            ];
            foreach ($operators as $role => [$email, $name]) {
                DB::table('users')->insertOrIgnore(['email' => $email, 'name' => $name, 'password' => Hash::make('ChangeMe123!'), 'email_verified_at' => $now, 'updated_at' => $now, 'created_at' => $now]);
                $operator = (int) DB::table('users')->where('email', $email)->value('id');
                DB::table('memberships')->updateOrInsert(['organization_id' => $coictId, 'user_id' => $operator], ['status' => 'active', 'updated_at' => $now, 'created_at' => $now]);
                PilotRoles::grant($coictId, $operator, $role);
            }

            $eventId = DB::table('events')->insertGetId(['organization_id' => $coictId, 'title' => 'CoICT Innovation Week', 'slug' => 'coict-innovation-week', 'description' => 'A week of demos, talks, and student-built technology.', 'status' => 'registration_open', 'visibility' => 'public', 'venue' => 'CoICT Main Auditorium', 'starts_at' => $now->copy()->addDays(14), 'ends_at' => $now->copy()->addDays(16), 'capacity' => 500, 'currency' => 'TZS', 'created_at' => $now, 'updated_at' => $now]);
            DB::table('ticket_categories')->insert([
                ['event_id' => $eventId, 'name' => 'Regular', 'price_minor' => 5000, 'currency' => 'TZS', 'inventory' => 450, 'per_order_limit' => 5, 'active' => true, 'created_at' => $now, 'updated_at' => $now],
                ['event_id' => $eventId, 'name' => 'VIP', 'price_minor' => 20000, 'currency' => 'TZS', 'inventory' => 50, 'per_order_limit' => 2, 'active' => true, 'created_at' => $now, 'updated_at' => $now],
            ]);
        }
        if (! DB::table('campaigns')->where(['organization_id' => $coictId, 'title' => 'Student Welfare Fund'])->exists()) {
            DB::table('campaigns')->insert(['organization_id' => $coictId, 'title' => 'Student Welfare Fund', 'description' => 'Support emergency welfare assistance for students.', 'target_minor' => 5000000, 'currency' => 'TZS', 'status' => 'published', 'allow_anonymous' => true, 'created_at' => $now, 'updated_at' => $now]);
        }
    }
}
