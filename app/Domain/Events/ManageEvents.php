<?php

namespace App\Domain\Events;

use App\Domain\Audit\AuditRecorder;
use App\Domain\Organizations\OrganizationAuthorization;
use App\Models\Event;
use Illuminate\Support\Carbon;

final class ManageEvents
{
    public function __construct(private AuditRecorder $audit) {}

    public function create(int $organizationId, int $userId, array $data): Event
    {
        $this->assertMember($organizationId, $userId);
        abort_if(Event::query()->where('organization_id', $organizationId)->where('slug', $data['slug'])->exists(), 422, 'That event URL name is already in use.');
        $event = Event::create(array_merge($data, ['organization_id' => $organizationId, 'status' => 'draft']));
        $this->audit->record('event.created', Event::class, $event->id, null, $event->toArray(), (int) $event->organization_id);

        return $event;
    }

    public function update(Event $event, int $userId, array $data): Event
    {
        $this->assertMember($event->organization_id, $userId);
        if (in_array($event->status, ['completed', 'cancelled'], true)) {
            abort(409, 'Closed events cannot be edited.');
        }
        $start = isset($data['starts_at']) ? Carbon::parse($data['starts_at']) : $event->starts_at;
        $end = isset($data['ends_at']) ? Carbon::parse($data['ends_at']) : $event->ends_at;
        abort_if($end <= $start, 422, 'Event end must be after start.');
        abort_if(isset($data['capacity']) && $event->ticketCategories()->sum('inventory') > (int) $data['capacity'], 422, 'Capacity cannot be less than the allocated ticket inventory.');
        $before = $event->toArray();
        $event->update($data);
        $this->audit->record('event.updated', Event::class, $event->id, $before, $event->fresh()->toArray(), (int) $event->organization_id);

        return $event->fresh();
    }

    public function publish(Event $event, int $userId): Event
    {
        $this->assertMember($event->organization_id, $userId);
        if ($event->status !== 'draft') {
            abort(409, 'Only draft events can be published.');
        }
        if ($event->ends_at <= $event->starts_at) {
            abort(422, 'Event end must be after start.');
        }
        $event->update(['status' => 'published']);
        $this->audit->record('event.published', Event::class, $event->id, ['status' => 'draft'], ['status' => 'published'], (int) $event->organization_id);

        return $event->fresh();
    }

    private function assertMember(int $organizationId, int $userId): void
    {
        abort_unless(app(OrganizationAuthorization::class)->forOrganization($organizationId, $userId, 'events.manage'), 403);
    }
}
