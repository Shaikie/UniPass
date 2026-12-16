<?php

namespace App\Domain\Ticketing;

use App\Models\Event;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class EventTicketAccess
{
    public function authorize(?Event $event, User $user): void
    {
        abort_unless($event !== null, 403);
        $membership = DB::table('memberships')->where(['organization_id' => $event->organization_id, 'user_id' => $user->id])->value('status');
        $admission = $this->admission($event, $user, $membership === null ? null : (string) $membership);
        abort_unless(in_array($admission, ['member', 'guest'], true), 403, $admission === 'verify'
            ? __('Verify your email to buy as a guest.') : __('An active membership is required.'));
        abort_if($admission === 'guest' && ! DB::table('organizations')->where(['id' => $event->organization_id, 'status' => 'active'])->exists(), 403);
    }

    /** @return 'member'|'guest'|'verify'|'unavailable' */
    public function admission(Event $event, User $user, ?string $membership): string
    {
        if ($membership === 'active') {
            return 'member';
        }
        if ($membership !== null || ! $event->allow_guests || $event->visibility !== 'public'
            || ! in_array($event->status, ['published', 'registration_open', 'ongoing'], true) || ! $event->ends_at->isFuture()) {
            return 'unavailable';
        }

        return $user->hasVerifiedEmail() ? 'guest' : 'verify';
    }
}
