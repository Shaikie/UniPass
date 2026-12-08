<?php
namespace App\Domain\Events;

use App\Domain\Audit\AuditRecorder;
use App\Models\Event;
use Illuminate\Support\Facades\DB;

final class ManageEvents
{
    public function __construct(private AuditRecorder $audit) {}

    public function create(int $organizationId, int $userId, array $data): Event
    {
        $this->assertMember($organizationId, $userId);
        $event = Event::create(array_merge($data, ['organization_id'=>$organizationId,'status'=>'draft']));
        $this->audit->record('event.created', Event::class, $event->id, null, $event->toArray());
        return $event;
    }

    public function update(Event $event, int $userId, array $data): Event
    {
        $this->assertMember($event->organization_id, $userId);
        if (in_array($event->status, ['completed','cancelled'], true)) throw new \RuntimeException('Closed events cannot be edited.');
        $before = $event->toArray();
        $event->update($data);
        $this->audit->record('event.updated', Event::class, $event->id, $before, $event->fresh()->toArray());
        return $event->fresh();
    }

    public function publish(Event $event, int $userId): Event
    {
        $this->assertMember($event->organization_id, $userId);
        if ($event->status !== 'draft') throw new \RuntimeException('Only draft events can be published.');
        if ($event->ends_at <= $event->starts_at) throw new \InvalidArgumentException('Event end must be after start.');
        $event->update(['status'=>'published']);
        $this->audit->record('event.published', Event::class, $event->id, ['status'=>'draft'], ['status'=>'published']);
        return $event->fresh();
    }

    private function assertMember(int $organizationId, int $userId): void
    {
        abort_unless(DB::table('memberships')->where('organization_id',$organizationId)->where('user_id',$userId)->where('status','active')->exists(), 403);
    }
}
