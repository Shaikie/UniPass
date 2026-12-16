<?php

namespace App\Http\Controllers;

use App\Domain\Reporting\ReportDownload;
use App\Models\PaymentIntent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class PaymentReceiptController extends Controller
{
    public function __invoke(Request $request, PaymentIntent $payment, ReportDownload $download): Response
    {
        abort_unless($payment->provider === 'sandbox' && in_array($payment->status, ['confirmed', 'refunded'], true)
            && $payment->amount_minor > 0 && $payment->provider_reference && ($payment->order_id !== null xor $payment->contribution_id !== null), 404);
        $owner = (int) $this->authenticatedUser($request)->id;
        $subject = $payment->order_id
            ? DB::table('orders as o')->join('events as e', fn ($join) => $join->on('e.id', '=', 'o.event_id')->on('e.organization_id', '=', 'o.organization_id'))
                ->where('o.organization_id', $payment->organization_id)->where('o.user_id', $owner)->where('o.id', $payment->order_id)->value('e.title')
            : DB::table('contributions as c')->join('campaigns as e', fn ($join) => $join->on('e.id', '=', 'c.campaign_id')->on('e.organization_id', '=', 'c.organization_id'))
                ->where('c.organization_id', $payment->organization_id)->where('c.user_id', $owner)->where('c.id', $payment->contribution_id)->value('e.title');
        abort_unless(is_string($subject), 404);

        return $download->render('pdf', 'unipass-sandbox-receipt-'.$payment->id.'.pdf', [
            ['Item', $subject],
            ['Reference', $payment->provider_reference],
            ['Confirmed (EAT)', ($payment->confirmed_at ?? $payment->created_at)?->copy()->timezone('Africa/Dar_es_Salaam')->format('Y-m-d H:i:s') ?? 'Not recorded'],
            ['Amount', $payment->currency.' '.$payment->amount_minor],
            ['Included platform fee', $payment->currency.' '.$payment->fee_minor],
            ['Status', ucfirst($payment->status)],
            ['Mode', 'Sandbox only. This is not proof of a real payment.'],
        ], 'UniPass sandbox receipt');
    }
}
