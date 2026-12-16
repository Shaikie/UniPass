<?php

namespace App\Domain\Privacy;

use App\Domain\Audit\AuditRecorder;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class AccountErasure
{
    public function __construct(private AuditRecorder $audit) {}

    public function request(int $user): object
    {
        return DB::transaction(function () use ($user) {
            User::query()->whereKey($user)->lockForUpdate()->firstOrFail();
            $active = DB::table('account_erasure_requests')->where('user_id', $user)
                ->whereIn('status', ['requested', 'approved'])->lockForUpdate()->first();
            if ($active) {
                return $active;
            }
            $id = DB::table('account_erasure_requests')->insertGetId([
                'user_id' => $user, 'status' => 'requested', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit->record('privacy.erasure_requested', 'account_erasure_request', $id, null, ['status' => 'requested']);

            return DB::table('account_erasure_requests')->where('id', $id)->firstOrFail();
        }, 3);
    }

    public function withdraw(int $user, int $id): bool
    {
        return $this->change($user, $id, 'withdrawn', ['requested', 'approved']);
    }

    public function review(int $id, string $status): bool
    {
        if (! in_array($status, ['approved', 'rejected'], true)) {
            return false;
        }
        $user = DB::table('account_erasure_requests')->where('id', $id)->value('user_id');

        return $user && $this->change((int) $user, $id, $status, ['requested']);
    }

    /** @param list<string> $allowed */
    private function change(int $user, int $id, string $next, array $allowed): bool
    {
        return DB::transaction(function () use ($user, $id, $next, $allowed) {
            User::query()->whereKey($user)->lockForUpdate()->firstOrFail();
            $entry = DB::table('account_erasure_requests')->where(['id' => $id, 'user_id' => $user])->lockForUpdate()->first();
            if (! $entry || (! in_array($entry->status, $allowed, true) && $entry->status !== $next)) {
                return false;
            }
            if ($entry->status === $next) {
                return true;
            }
            DB::table('account_erasure_requests')->where(['id' => $id, 'user_id' => $user])->update([
                'status' => $next, 'reviewed_at' => $next === 'withdrawn' ? $entry->reviewed_at : now(), 'updated_at' => now(),
            ]);
            $this->audit->record('privacy.erasure_'.$next, 'account_erasure_request', $id, ['status' => $entry->status], ['status' => $next]);

            return true;
        }, 3);
    }
}
