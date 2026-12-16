<?php

namespace App\Http\Controllers;

use App\Domain\Ticketing\WalletCredential;
use App\Models\Event;
use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class WalletTicketPdfController extends Controller
{
    public function __invoke(Request $request, string $publicId, WalletCredential $credentials): Response
    {
        [$ticket, $code] = $credentials->forOwner($this->authenticatedUser($request)->id, $publicId);
        $event = Event::query()->where('organization_id', $ticket->organization_id)->findOrFail($ticket->event_id);
        abort_unless(in_array($event->status, ['published', 'registration_open', 'ongoing', 'closed'], true), 409, __('Event is closed.'));
        $seat = DB::table('event_seats as es')->join('seats as s', 's.id', '=', 'es.seat_id')
            ->where(['es.event_id' => $event->id, 'es.ticket_id' => $ticket->id])->value('s.label');

        $options = new Options;
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $pdf = new Dompdf($options);
        $pdf->setPaper('A5', 'portrait');
        $pdf->loadHtml(view('wallet.ticket-pdf', ['event' => $event, 'ticket' => $ticket, 'seat' => $seat])->render(), 'UTF-8');
        $pdf->render();

        // Draw vector cells with a four-module quiet zone; no remote image or GD.
        $matrix = Encoder::encode($code, ErrorCorrectionLevel::M())->getMatrix();
        $size = $matrix->getWidth();
        $module = (int) floor(156 / ($size + 8));
        $canvas = $pdf->getCanvas();
        $canvas->filled_rectangle(32, 30, ($size + 8) * $module, ($size + 8) * $module, [1, 1, 1]);
        for ($y = 0; $y < $size; $y++) {
            for ($x = 0; $x < $size; $x++) {
                if ($matrix->get($x, $y) === 1) {
                    $canvas->filled_rectangle(32 + ($x + 4) * $module, 30 + ($y + 4) * $module, $module, $module, [0, 0, 0]);
                }
            }
        }

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="unipass-ticket-'.$ticket->public_id.'.pdf"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
