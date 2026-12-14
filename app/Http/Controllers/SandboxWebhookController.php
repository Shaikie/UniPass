<?php

namespace App\Http\Controllers;

use App\Domain\Payments\SandboxContributionEvents;
use Illuminate\Http\Request;

class SandboxWebhookController extends Controller
{
    public function __invoke(Request $request, SandboxContributionEvents $events)
    {
        abort_unless(app()->environment(['local', 'testing']) && config('unipass.payment_mode') === 'sandbox'
            && config('unipass.sandbox_async_contributions'), 404);
        $timestamp = $request->header('X-UniPass-Timestamp', '');
        $signature = $request->header('X-UniPass-Signature', '');
        abort_unless(preg_match('/^\d{10}$/D', $timestamp), 401, 'Invalid sandbox event timestamp.');

        return response()->json(['result' => $events->receive($request->getContent(), $signature, (int) $timestamp)]);
    }
}
