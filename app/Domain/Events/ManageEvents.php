<?php

namespace App\Domain\Events;

use App\Domain\Audit\AuditRecorder;
use App\Domain\Organizations\OrganizationAuthorization;
use App\Models\Event;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class ManageEvents
{
    public function __construct(private AuditRecorder $audit) {}

    /** @param array{slug: string, title: string, starts_at: string, ends_at: string, description?: string|null, venue?: string|null, visibility?: string, allow_guests?: bool, capacity?: int|null, currency?: string, fee_type?: string} $data */
    public function create(int $organizationId, int $userId, array $data): Event
    {
        $this->assertMember($organizationId, $userId);
        abort_if(($data['allow_guests'] ?? false) && ($data['visibility'] ?? 'public') !== 'public', 422, __('Guest tickets are available only for public events.'));
        abort_if(Event::query()->where('organization_id', $organizationId)->where('slug', $data['slug'])->exists(), 422, __('That event URL name is already in use.'));
        $event = Event::create(array_merge($data, ['organization_id' => $organizationId, 'status' => 'draft']));
        $this->audit->record('event.created', Event::class, $event->id, null, $event->toArray(), (int) $event->organization_id);

        return $event;
    }

    /** @param array{title?: string, description?: string|null, venue?: string|null, starts_at?: string, ends_at?: string, visibility?: string, allow_guests?: bool, capacity?: int|null} $data */
    public function update(Event $event, int $userId, array $data): Event
    {
        $this->assertMember($event->organization_id, $userId);

        return DB::transaction(function () use ($event, $data) {
            $event = Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            if (in_array($event->status, ['pending_approval', 'completed', 'cancelled'], true)
                || ($event->status !== 'draft' && ModerateEvent::required((int) $event->organization_id))) {
                abort(409, __('Events under review, approved, or closed cannot be edited.'));
            }
            $guests = $data['allow_guests'] ?? (bool) $event->allow_guests;
            $visibility = $data['visibility'] ?? $event->visibility;
            abort_if($guests && $visibility !== 'public', 422, __('Guest tickets are available only for public events.'));
            abort_if($event->status !== 'draft' && $guests !== (bool) $event->allow_guests, 409, __('Guest admission can only be changed in a draft.'));
            $start = isset($data['starts_at']) ? Carbon::parse($data['starts_at']) : $event->starts_at;
            $end = isset($data['ends_at']) ? Carbon::parse($data['ends_at']) : $event->ends_at;
            abort_if($end <= $start, 422, __('Event end must be after start.'));
            abort_if(isset($data['capacity']) && $event->ticketCategories()->sum('inventory') > (int) $data['capacity'], 422, __('Capacity cannot be less than the allocated ticket inventory.'));
            $before = $event->toArray();
            $event->update($data);
            $event->refresh();
            $this->audit->record('event.updated', Event::class, $event->id, $before, $event->toArray(), (int) $event->organization_id);

            return $event;
        }, 3);
    }

    public function publish(Event $event, int $userId): Event
    {
        $this->assertMember($event->organization_id, $userId);

        return DB::transaction(function () use ($event, $userId) {
            $event = Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            abort_unless($event->status === 'draft', 409, __('Only draft events can be submitted.'));
            abort_unless($event->ends_at > $event->starts_at && $event->ends_at->isFuture(), 422, __('Check the event dates.'));
            $status = ModerateEvent::required((int) $event->organization_id) ? 'pending_approval' : 'published';
            $event->update(['status' => $status]);
            if ($status === 'pending_approval') {
                DB::table('event_review_requests')->insert(['organization_id' => $event->organization_id, 'event_id' => $event->id,
                    'submitted_by' => $userId, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
            }
            $this->audit->record('event.'.$status, Event::class, $event->id, ['status' => 'draft'], ['status' => $status], (int) $event->organization_id);

            return $event;
        }, 3);
    }

    private function assertMember(int $organizationId, int $userId): void
    {
        abort_unless(app(OrganizationAuthorization::class)->forOrganization($organizationId, $userId, 'events.manage'), 403);
    }
}
