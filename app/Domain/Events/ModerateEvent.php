<?php

namespace App\Domain\Events;

use App\Domain\Audit\AuditRecorder;
use App\Domain\Organizations\OrganizationAuthorization;
use App\Models\Event;
use Illuminate\Support\Facades\DB;

final class ModerateEvent
{
    public const LIVE = ['published', 'registration_open', 'ongoing', 'closed', 'completed'];

    public static function required(int $organization): bool
    {
        return (bool) (DB::table('feature_flags')->where(['organization_id' => $organization, 'key' => 'event_moderation_required'])->value('enabled') ?? app()->environment('production'));
    }

    public function decide(Event $event, int $actor, string $decision, ?string $reason): Event
    {
        abort_unless(app(OrganizationAuthorization::class)->forOrganization((int) $event->organization_id, $actor, 'staff.manage'), 403);

        return DB::transaction(function () use ($event, $actor, $decision, $reason) {
            $event = Event::query()->whereKey($event->id)->where('organization_id', $event->organization_id)->lockForUpdate()->firstOrFail();
            abort_unless($event->status === 'pending_approval', 409);
            $query = DB::table('event_review_requests')->where(['organization_id' => $event->organization_id, 'event_id' => $event->id, 'status' => 'pending']);
            $review = $query->lockForUpdate()->first();
            abort_unless($review && (int) $review->submitted_by !== $actor, 403, __('A different staff administrator must review the event.'));
            abort_if($decision === 'approved' && ! $event->ends_at->isFuture(), 409, __('An ended event cannot be published.'));
            $status = $decision === 'approved' ? 'published' : 'draft';
            $query->where('id', $review->id)->update(['status' => $decision, 'decided_by' => $actor, 'reason' => $reason, 'updated_at' => now()]);
            $event->update(['status' => $status]);
            app(AuditRecorder::class)->record('event.review_'.$decision, Event::class, $event->id, ['status' => 'pending_approval'], ['status' => $status, 'review_id' => $review->id], (int) $event->organization_id);

            return $event;
        }, 3);
    }
}
