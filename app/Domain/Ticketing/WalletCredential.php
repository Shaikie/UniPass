<?php

namespace App\Domain\Ticketing;

use App\Domain\Checkin\TicketToken;
use App\Models\Ticket;

final class WalletCredential
{
    public function __construct(private readonly TicketToken $tokens) {}

    /** @return array{Ticket, string} */
    public function forOwner(int $owner, string $publicId): array
    {
        $ticket = Ticket::query()->where(['user_id' => $owner, 'public_id' => $publicId])->firstOrFail();
        abort_unless($ticket->status === 'valid', 409, __('This ticket is no longer valid.'));
        $code = $this->tokens->issue($ticket->public_id);
        abort_unless(hash_equals($ticket->secret_hash, hash('sha256', $code)), 409, __('This ticket must be reissued by the organizer.'));

        return [$ticket, $code];
    }
}
