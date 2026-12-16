<?php

namespace App\Domain\Checkin;

use App\Models\Checkin;
use App\Models\Event;
use App\Models\Ticket;
use Illuminate\Support\Facades\DB;

final class ScanTicket
{
    public function __construct(private TicketToken $tokens) {}

    public function execute(int $organizationId, int $eventId, string $publicId, ?int $verifierId, ?string $gate, ?string $token = null, ?string $offlineScanId = null): string
    {
        return DB::transaction(function () use ($organizationId, $eventId, $publicId, $verifierId, $gate, $token, $offlineScanId) {
            if ($token === null) {
                return 'invalid';
            }

            $verifiedId = $this->tokens->verify($token);
            if ($verifiedId === null || ! hash_equals($verifiedId, $publicId)) {
                return 'invalid';
            }

            if ($offlineScanId !== null) {
                DB::table('users')->where('id', $verifierId)->lockForUpdate()->first();
                $receipt = Checkin::query()->where([
                    'organization_id' => $organizationId, 'event_id' => $eventId, 'verifier_id' => $verifierId, 'offline_scan_id' => $offlineScanId,
                ])->lockForUpdate()->first();
                if ($receipt) {
                    return $receipt->token_fingerprint !== null && hash_equals($receipt->token_fingerprint, hash('sha256', $token)) ? $receipt->result : 'invalid';
                }
            }

            // Keep the event open through the ticket transition; completing it takes an exclusive lock.
            $event = Event::query()->whereKey($eventId)->where('organization_id', $organizationId)->sharedLock()->first();
            if (! $event || ! in_array($event->status, ['published', 'registration_open', 'ongoing', 'closed'], true)) {
                return 'closed';
            }

            $ticket = Ticket::query()->where('organization_id', $organizationId)->where('event_id', $eventId)->where('public_id', $publicId)->lockForUpdate()->first();
            if ($ticket && ! hash_equals($ticket->secret_hash, hash('sha256', $token))) {
                $ticket = null;
            }
            $result = 'invalid';
            if ($ticket && $ticket->organization_id === $organizationId && $ticket->event_id === $eventId) {
                $result = match ($ticket->status) {
                    'cancelled' => 'cancelled',
                    'expired' => 'expired',
                    'used' => 'already_used',
                    'valid' => 'valid',
                    default => 'invalid',
                };
                if ($result === 'valid') {
                    $ticket->update(['status' => 'used', 'used_at' => now(), 'used_gate' => $gate]);
                }
            }
            Checkin::create(['organization_id' => $organizationId, 'event_id' => $eventId, 'ticket_id' => $ticket?->id, 'verifier_id' => $verifierId, 'gate' => $gate, 'result' => $result, 'offline_scan_id' => $offlineScanId, 'token_fingerprint' => hash('sha256', $offlineScanId === null ? $publicId : $token), 'scanned_at' => now()]);

            return $result;
        }, 3);
    }
}
