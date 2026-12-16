<?php

namespace App\Http\Controllers;

use App\Domain\Audit\AuditRecorder;
use App\Domain\Events\ModerateEvent;
use App\Domain\Organizations\OrganizationAuthorization;
use App\Models\Event;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class EventOperationsController extends Controller
{
    public function decide(Request $request, Event $event, ModerateEvent $action): JsonResponse
    {
        $data = $request->validate(['decision' => 'required|in:approved,rejected', 'reason' => 'nullable|required_if:decision,rejected|string|max:400']);

        return response()->json($action->decide($event, (int) $this->authenticatedUser($request)->id, $data['decision'], $data['reason'] ?? null));
    }

    public function post(Request $request, Event $event, OrganizationAuthorization $authorization, AuditRecorder $audit): JsonResponse
    {
        abort_unless($authorization->forOrganization((int) $event->organization_id, (int) $this->authenticatedUser($request)->id, 'events.manage'), 403);
        $data = $request->validate(['title' => 'required|string|max:160', 'body' => 'required|string|max:3000']);

        return DB::transaction(function () use ($request, $event, $audit, $data) {
            $event = Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($event->status, ModerateEvent::LIVE, true) && $event->visibility !== 'private', 409, __('Only published member-visible events can have announcements.'));
            $id = DB::table('event_announcements')->insertGetId($data + [
                'organization_id' => $event->organization_id, 'event_id' => $event->id, 'created_by' => $this->authenticatedUser($request)->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $audit->record('event.announcement_created', Event::class, $event->id, null, ['announcement_id' => $id], (int) $event->organization_id);

            return response()->json(['id' => $id], 201);
        }, 3);
    }

    public function list(Request $request, Event $event): JsonResponse
    {
        abort_unless(in_array($event->status, ModerateEvent::LIVE, true) && $event->visibility !== 'private'
            && DB::table('organizations')->where(['id' => $event->organization_id, 'status' => 'active'])->exists()
            && DB::table('memberships')->where(['organization_id' => $event->organization_id, 'user_id' => $this->authenticatedUser($request)->id, 'status' => 'active'])->exists(), 404);

        return response()->json(['announcements' => DB::table('event_announcements')
            ->where(['organization_id' => $event->organization_id, 'event_id' => $event->id])->latest('id')->limit(30)
            ->get(['id', 'title', 'body', 'created_at'])])->header('Cache-Control', 'private, no-store');
    }
}
