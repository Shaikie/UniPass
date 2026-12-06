<?php
namespace App\Domain\Checkin;

use App\Models\Checkin;
use App\Models\Ticket;
use Illuminate\Support\Facades\DB;

final class ScanTicket
{
    public function execute(int $organizationId, int $eventId, string $publicId, ?int $verifierId, ?string $gate): string
    {
        return DB::transaction(function () use ($organizationId, $eventId, $publicId, $verifierId, $gate) {
            $ticket = Ticket::query()->where('public_id',$publicId)->lockForUpdate()->first();
            $result = 'invalid';
            if ($ticket && $ticket->organization_id === $organizationId && $ticket->event_id === $eventId) {
                $result = match ($ticket->status) {
                    'cancelled' => 'cancelled',
                    'expired' => 'expired',
                    'used' => 'already_used',
                    default => 'valid',
                };
                if ($result === 'valid') $ticket->update(['status'=>'used','used_at'=>now(),'used_gate'=>$gate]);
            }
            Checkin::create(['organization_id'=>$organizationId,'event_id'=>$eventId,'ticket_id'=>$ticket?->id,'verifier_id'=>$verifierId,'gate'=>$gate,'result'=>$result,'token_fingerprint'=>hash('sha256',$publicId),'scanned_at'=>now()]);
            return $result;
        });
    }
}
