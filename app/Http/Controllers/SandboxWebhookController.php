<?php

namespace App\Http\Controllers;

use App\Domain\Payments\SandboxContributionEvents;
use App\Domain\Payments\SandboxTicketEvents;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SandboxWebhookController extends Controller
{
    public function __invoke(Request $request, SandboxContributionEvents $events): JsonResponse
    {
        return $this->handle($request, $events, 'sandbox_async_contributions');
    }

    public function tickets(Request $request, SandboxTicketEvents $events): JsonResponse
    {
        return $this->handle($request, $events, 'sandbox_async_tickets');
    }

    private function handle(Request $request, SandboxContributionEvents|SandboxTicketEvents $events, string $flag): JsonResponse
    {
        abort_unless(app()->environment(['local', 'testing']) && config('unipass.payment_mode') === 'sandbox'
            && config('unipass.'.$flag), 404);
        $timestamp = $request->header('X-UniPass-Timestamp', '');
        $signature = $request->header('X-UniPass-Signature', '');
        abort_unless(preg_match('/^\d{10}$/D', $timestamp) === 1, 401, __('Invalid sandbox event timestamp.'));

        return response()->json(['result' => $events->receive($request->getContent(), $signature, (int) $timestamp)]);
    }
}
