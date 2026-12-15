<?php

namespace App\Http\Controllers;

use App\Domain\Audit\AuditRecorder;
use App\Domain\Events\ModerateEvent;
use App\Domain\Events\TransitionEvent;
use App\Domain\Organizations\OrganizationAuthorization;
use App\Models\Event;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

final class EventLifecycleController extends Controller
{
    public function transition(Request $request, Event $event, TransitionEvent $transition)
    {
        $data = $request->validate([
            'action' => 'required|in:close_registration,start,cancel,postpone,reschedule',
            'reason' => 'nullable|required_if:action,cancel,postpone|string|max:300',
            'starts_at' => 'required_if:action,reschedule|date|after:now',
            'ends_at' => 'required_if:action,reschedule|date|after:starts_at',
        ]);

        return response()->json($transition->execute($event, (int) $request->user()->id, $data));
    }

    public function upload(Request $request, Event $event, OrganizationAuthorization $authorization, AuditRecorder $audit)
    {
        abort_unless($authorization->forOrganization((int) $event->organization_id, (int) $request->user()->id, 'events.manage'), 403);
        $data = $request->validate(['cover' => 'required|file|mimetypes:image/png,image/jpeg,image/webp|max:2048|dimensions:min_width=1,min_height=1,max_width=4096,max_height=4096']);
        $file = $data['cover'];
        $mime = $file->getMimeType();
        abort_unless(in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true), 422);
        $path = $file->storeAs('event-covers/'.$event->organization_id.'/'.$event->id, (string) Str::ulid(), 'local');
        abort_unless($path, 503, 'Cover storage is unavailable.');

        try {
            $prior = DB::transaction(function () use ($event, $path, $mime, $audit) {
                $locked = Event::query()->whereKey($event->id)->where('organization_id', $event->organization_id)->lockForUpdate()->firstOrFail();
                abort_unless($locked->status === 'draft', 409, 'Only draft covers may be changed.');
                $prior = $locked->cover_path;
                $locked->forceFill(['cover_path' => $path, 'cover_mime' => $mime])->save();
                $audit->record('event.cover_updated', Event::class, $locked->id, null, ['cover_available' => true], (int) $locked->organization_id);

                return $prior;
            }, 3);
        } catch (\Throwable $exception) {
            Storage::disk('local')->delete($path);
            throw $exception;
        }
        if ($prior) {
            Storage::disk('local')->delete($prior);
        }

        return response()->json(['cover_available' => true], 201);
    }

    public function cover(Request $request, Event $event, OrganizationAuthorization $authorization)
    {
        $user = $request->user();
        $operator = $user && ($authorization->forOrganization((int) $event->organization_id, (int) $user->id, 'events.manage')
            || $authorization->forOrganization((int) $event->organization_id, (int) $user->id, 'staff.manage'));
        $visible = in_array($event->status, ModerateEvent::LIVE, true) && ($event->visibility === 'public'
            || ($event->visibility === 'restricted' && $user && DB::table('memberships')->where(['organization_id' => $event->organization_id, 'user_id' => $user->id, 'status' => 'active'])->exists()));
        abort_unless($event->cover_path && ($operator || $visible)
            && DB::table('organizations')->where(['id' => $event->organization_id, 'status' => 'active'])->exists()
            && in_array($event->cover_mime, ['image/png', 'image/jpeg', 'image/webp'], true) && Storage::disk('local')->exists($event->cover_path), 404);

        return Storage::disk('local')->response($event->cover_path, 'event-cover', [
            'Content-Type' => $event->cover_mime,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
