<?php

namespace App\Domain\Events;

use App\Domain\Audit\AuditRecorder;
use App\Domain\Organizations\OrganizationAuthorization;
use App\Models\Event;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class TransitionEvent
{
    /** @param array{action: string, reason?: string|null, starts_at?: string, ends_at?: string} $input */
    public function execute(Event $event, int $actor, array $input): Event
    {
        abort_unless(app(OrganizationAuthorization::class)->forOrganization((int) $event->organization_id, $actor, 'events.manage'), 403);

        return DB::transaction(function () use ($event, $input) {
            // Lock the sales rows first, in the same direction as checkout.
            $event->ticketCategories()->orderBy('id')->lockForUpdate()->get(['id']);
            $event = Event::query()->whereKey($event->id)->where('organization_id', $event->organization_id)->lockForUpdate()->firstOrFail();
            $before = $event->status;
            $data = match ($input['action']) {
                'close_registration' => ['status' => 'closed'],
                'start' => ['status' => 'ongoing'],
                'cancel' => ['status' => 'cancelled'],
                'postpone' => ['status' => 'postponed'],
                'reschedule' => $this->reschedule($input['starts_at'] ?? null, $input['ends_at'] ?? null),
                default => abort(422, __('Unknown event transition.')),
            };
            $allowed = match ($input['action']) {
                'close_registration' => in_array($before, ['published', 'registration_open', 'ongoing'], true),
                'start' => in_array($before, ['published', 'registration_open'], true) && ! $event->starts_at->isFuture() && $event->ends_at->isFuture(),
                'cancel', 'postpone' => in_array($before, ['draft', 'published', 'registration_open', 'closed'], true) && $event->starts_at->isFuture(),
                'reschedule' => $before === 'postponed',
            };
            abort_unless($allowed, 409, __('This transition is unavailable for the current event status or dates.'));
            if (in_array($input['action'], ['cancel', 'postpone'], true)) {
                $orders = DB::table('orders')->where(['organization_id' => $event->organization_id, 'event_id' => $event->id])
                    ->whereNotIn('status', ['expired', 'failed', 'refunded', 'compensated'])->lockForUpdate()->first();
                abort_if($orders !== null, 409, __('Resolve all open or paid orders before postponing or cancelling.'));
                DB::table('reservations')->where(['organization_id' => $event->organization_id, 'event_id' => $event->id, 'status' => 'held'])
                    ->update(['status' => 'expired', 'updated_at' => now()]);
                DB::table('seat_holds')->where(['event_id' => $event->id, 'status' => 'held'])
                    ->update(['status' => 'expired', 'updated_at' => now()]);
            }
            $event->update($data);
            app(AuditRecorder::class)->record('event.'.$input['action'], Event::class, $event->id, ['status' => $before],
                ['status' => $event->status, 'reason' => $input['reason'] ?? null], (int) $event->organization_id);

            return $event;
        }, 3);
    }

    /** @return array{status: string, starts_at: Carbon, ends_at: Carbon} */
    private function reschedule(?string $startsAt, ?string $endsAt): array
    {
        if ($startsAt === null || $endsAt === null) {
            abort(422, __('Choose new start and end dates.'));
        }

        return ['status' => 'draft', 'starts_at' => Carbon::parse($startsAt), 'ends_at' => Carbon::parse($endsAt)];
    }
}
