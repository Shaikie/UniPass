<?php

namespace App\Domain\Organizations;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class Entitlements
{
    public const CORE = ['admin_seats' => 10, 'marketplace' => false, 'branding' => false];

    /** @return array<array-key, mixed> */
    public function features(int $organization): array
    {
        $record = $this->subscription($organization);
        $data = $record ? json_decode($record->features, true) : [];

        return array_replace(self::CORE, is_array($data) ? $data : []);
    }

    public function subscription(int $organization): ?\stdClass
    {
        return DB::table('subscriptions as s')->join('plans as p', 'p.id', '=', 's.plan_id')
            ->where('s.organization_id', $organization)->where('s.status', 'active')
            ->where('s.starts_at', '<=', now())->where(fn ($q) => $q->whereNull('s.ends_at')->orWhere('s.ends_at', '>', now()))
            ->where('p.active', true)->orderByDesc('s.starts_at')->orderByDesc('s.id')
            ->first(['p.code', 'p.name', 'p.features', 's.ends_at']);
    }

    /** Must run with the organization row locked; windows are start-inclusive and end-exclusive. */
    public function authorizeStaffSeat(int $org, int $user, DateTimeInterface|string $startsAt, DateTimeInterface|string|null $endsAt): void
    {
        $limit = max(1, (int) $this->features($org)['admin_seats']);
        $from = max(now()->getTimestamp(), CarbonImmutable::parse($startsAt)->getTimestamp());
        $to = $endsAt === null ? PHP_INT_MAX : CarbonImmutable::parse($endsAt)->getTimestamp();
        $points = [];
        $rows = DB::table('role_assignments as a')->join('roles as r', 'r.id', '=', 'a.role_id')
            ->join('memberships as m', fn ($join) => $join->on('m.organization_id', '=', 'a.organization_id')->on('m.user_id', '=', 'a.user_id'))
            ->leftJoin('leadership_terms as t', fn ($join) => $join->on('t.id', '=', 'a.term_id')->on('t.organization_id', '=', 'a.organization_id'))
            ->where('a.organization_id', $org)->where('m.status', 'active')->where('a.user_id', '!=', $user)
            ->whereNull('a.revoked_at')->where('r.organization_id', $org)->where('r.guard_name', 'web')
            ->whereIn('r.name', array_keys(PilotRoles::PERMISSIONS))
            ->where(fn ($q) => $q->whereNull('a.expires_at')->orWhere('a.expires_at', '>', now()))
            ->where(fn ($q) => $q->whereNull('a.term_id')->orWhere('t.expires_at', '>', now()))
            ->select(['a.user_id', 'a.starts_at', 'a.expires_at', 't.starts_at as term_start', 't.expires_at as term_end'])->cursor();
        foreach ($rows as $row) {
            $start = max($from, CarbonImmutable::parse($row->starts_at)->getTimestamp(), $row->term_start ? CarbonImmutable::parse($row->term_start)->getTimestamp() : 0);
            $end = min($to, $row->expires_at ? CarbonImmutable::parse($row->expires_at)->getTimestamp() : PHP_INT_MAX,
                $row->term_end ? CarbonImmutable::parse($row->term_end)->getTimestamp() : PHP_INT_MAX);
            if ($start < $end) {
                $points[$start][$row->user_id] = ($points[$start][$row->user_id] ?? 0) + 1;
                $points[$end][$row->user_id] = ($points[$end][$row->user_id] ?? 0) - 1;
            }
        }
        ksort($points, SORT_NUMERIC);
        $active = [];
        foreach ($points as $changes) {
            foreach ($changes as $id => $change) {
                $active[$id] = ($active[$id] ?? 0) + $change;
                if ($active[$id] <= 0) {
                    unset($active[$id]);
                }
            }
            if (count($active) >= $limit) {
                throw ValidationException::withMessages(['role' => __('This appointment would exceed the organization’s staff seat limit during its term.')]);
            }
        }
    }
}
