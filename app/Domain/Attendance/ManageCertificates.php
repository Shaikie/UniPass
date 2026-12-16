<?php

namespace App\Domain\Attendance;

use App\Domain\Audit\AuditRecorder;
use App\Domain\Organizations\OrganizationAuthorization;
use App\Models\Event;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class ManageCertificates
{
    public function __construct(
        private readonly OrganizationAuthorization $authorization,
        private readonly AuditRecorder $audit,
    ) {}

    public function closeEvent(Event $event, int $actor, bool $certificates): Event
    {
        abort_unless($this->authorization->forOrganization((int) $event->organization_id, $actor, 'events.manage'), 403);

        return DB::transaction(function () use ($event, $certificates) {
            $event = Event::query()->lockForUpdate()->findOrFail($event->id);
            abort_unless($event->ends_at->isPast() && in_array($event->status, ['published', 'registration_open', 'ongoing', 'closed'], true), 409, __('End the event before closing attendance.'));
            $before = ['status' => $event->status, 'attendance_certificates' => (bool) $event->attendance_certificates];
            $event->forceFill(['status' => 'completed', 'attendance_certificates' => $certificates])->save();
            $this->audit->record('event.completed', Event::class, $event->id, $before, [
                'status' => 'completed', 'attendance_certificates' => $certificates,
            ], (int) $event->organization_id);

            return $event;
        }, 3);
    }

    public function issue(Event $event, User $user): \stdClass
    {
        return DB::transaction(function () use ($event, $user) {
            $event = Event::query()->lockForUpdate()->findOrFail($event->id);
            $org = DB::table('organizations')->where('id', $event->organization_id)->where('status', 'active')->first();
            abort_unless($org && $event->status === 'completed' && $event->attendance_certificates, 404);
            $attended = DB::table('checkins as c')->join('tickets as t', fn ($join) => $join->on('t.id', '=', 'c.ticket_id')->on('t.event_id', '=', 'c.event_id')->on('t.organization_id', '=', 'c.organization_id'))
                ->where('c.organization_id', $event->organization_id)->where('c.event_id', $event->id)
                ->where('c.result', 'valid')->where('t.status', 'used')->where('t.user_id', $user->id)->exists();
            abort_unless($attended, 403, __('Attendance was not confirmed for this account.'));
            $key = ['organization_id' => $event->organization_id, 'event_id' => $event->id, 'user_id' => $user->id];
            $existing = DB::table('attendance_certificates')->where($key)->first();
            if ($existing) {
                abort_if($existing->revoked_at !== null, 410, __('This certificate has been revoked.'));

                return $existing;
            }
            $id = DB::table('attendance_certificates')->insertGetId([
                ...$key, 'public_code' => bin2hex(random_bytes(32)), 'event_title' => $event->title,
                'recipient_name' => $user->name, 'issuer_name' => $org->name, 'event_date' => $event->starts_at, 'issued_at' => now(),
            ]);
            $this->audit->record('attendance.certificate.issued', 'attendance_certificate', $id, null, ['event_id' => $event->id], (int) $event->organization_id);

            return DB::table('attendance_certificates')->where($key)->where('id', $id)->firstOrFail();
        }, 3);
    }

    public function revoke(Event $event, string $code, int $actor): void
    {
        abort_unless($this->authorization->forOrganization((int) $event->organization_id, $actor, 'events.manage'), 403);

        DB::transaction(function () use ($event, $code) {
            $certificate = DB::table('attendance_certificates')
                ->where(['organization_id' => $event->organization_id, 'event_id' => $event->id, 'public_code' => $code])
                ->lockForUpdate()->first();
            abort_unless($certificate !== null, 404);
            if ($certificate->revoked_at === null) {
                DB::table('attendance_certificates')->where('id', $certificate->id)->where('organization_id', $event->organization_id)->update(['revoked_at' => now()]);
                $this->audit->record('attendance.certificate.revoked', 'attendance_certificate', $certificate->id, null, ['event_id' => $event->id], (int) $event->organization_id);
            }
        }, 3);
    }
}
