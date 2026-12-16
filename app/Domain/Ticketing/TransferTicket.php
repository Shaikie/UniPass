<?php

namespace App\Domain\Ticketing;

use App\Domain\Audit\AuditRecorder;
use App\Domain\Checkin\TicketToken;
use App\Models\Ticket;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class TransferTicket
{
    public function __construct(private TicketToken $tokens, private AuditRecorder $audit) {}

    public function offer(int $owner, string $ticketCode, string $email): string
    {
        $ticket = Ticket::query()->where(['public_id' => $ticketCode, 'user_id' => $owner])->firstOrFail();

        return DB::transaction(function () use ($owner, $ticket, $email) {
            $locked = $this->lock($ticket->id);
            abort_unless($locked->user_id === $owner, 404);
            $recipient = DB::table('users')->where('email', Str::lower(trim($email)))->whereNotNull('email_verified_at')->value('id');
            abort_unless($recipient && (int) $recipient !== $owner && $this->member($locked, (int) $recipient), 422, __('Use a verified eligible member of the event organization.'));
            DB::table('ticket_transfers')->where(['ticket_id' => $locked->id, 'status' => 'pending'])
                ->where('expires_at', '<=', now())->update(['status' => 'expired', 'updated_at' => now()]);
            abort_if(DB::table('ticket_transfers')->where(['ticket_id' => $locked->id, 'status' => 'pending'])->lockForUpdate()->first() !== null, 409, __('This ticket already has an active transfer.'));
            $code = (string) Str::ulid();
            $id = DB::table('ticket_transfers')->insertGetId([
                'organization_id' => $locked->organization_id, 'ticket_id' => $locked->id, 'from_user_id' => $owner,
                'to_user_id' => $recipient, 'public_id' => $code, 'status' => 'pending', 'expires_at' => now()->addHours(24),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit->record('ticket.transfer_offered', 'ticket_transfer', $id, null, ['ticket_id' => $locked->id], (int) $locked->organization_id);

            return $code;
        }, 3);
    }

    public function respond(int $actor, string $code, string $decision): string
    {
        $scope = $decision === 'cancel' ? 'from_user_id' : 'to_user_id';
        $seed = DB::table('ticket_transfers')->where(['public_id' => $code, $scope => $actor])->first();
        abort_unless($seed !== null, 404);

        return DB::transaction(function () use ($actor, $seed, $decision, $scope) {
            $ticket = $decision === 'accept' ? $this->lock($seed->ticket_id) : Ticket::query()->whereKey($seed->ticket_id)->lockForUpdate()->firstOrFail();
            $offer = DB::table('ticket_transfers')->where(['id' => $seed->id, $scope => $actor, 'organization_id' => $ticket->organization_id])->lockForUpdate()->first();
            abort_unless($offer !== null, 404);
            $next = ['accept' => 'accepted', 'cancel' => 'cancelled', 'decline' => 'declined'][$decision];
            if ($offer->status === $next) {
                return $next;
            }
            abort_unless($offer->status === 'pending' && now()->lt($offer->expires_at), 409, __('This transfer is no longer available.'));
            if ($decision === 'accept') {
                abort_unless((int) $ticket->user_id === (int) $offer->from_user_id && $this->member($ticket, $actor), 409, __('This ticket can no longer be transferred.'));
                $newCode = (string) Str::ulid();
                $ticket->update(['user_id' => $actor, 'public_id' => $newCode, 'secret_hash' => hash('sha256', $this->tokens->issue($newCode))]);
            }
            DB::table('ticket_transfers')->where('id', $offer->id)->update(['status' => $next, 'updated_at' => now()]);
            $this->audit->record('ticket.transfer_'.$next, 'ticket_transfer', (int) $offer->id, ['status' => 'pending'], ['status' => $next], (int) $ticket->organization_id);

            return $next;
        }, 3);
    }

    private function lock(int $id): Ticket
    {
        $seed = Ticket::query()->findOrFail($id);
        $payment = DB::table('payment_intents')->where(['order_id' => $seed->order_id, 'organization_id' => $seed->organization_id])->lockForUpdate()->first();
        $ticket = Ticket::query()->whereKey($id)->lockForUpdate()->firstOrFail();
        $open = DB::table('events')->where(['id' => $ticket->event_id, 'organization_id' => $ticket->organization_id])
            ->whereIn('status', ['published', 'registration_open', 'ongoing'])->where('ends_at', '>', now())->exists();
        abort_unless($open && $ticket->status === 'valid' && $payment && $payment->status === 'confirmed'
            && DB::table('refunds')->where(['payment_intent_id' => $payment->id, 'organization_id' => $ticket->organization_id, 'status' => 'requested'])->lockForUpdate()->first() === null, 409, __('Only valid tickets for open events without a pending refund can be transferred.'));

        return $ticket;
    }

    private function member(Ticket $ticket, int $user): bool
    {
        return DB::table('memberships')->where(['organization_id' => $ticket->organization_id, 'user_id' => $user, 'status' => 'active'])->exists();
    }
}
