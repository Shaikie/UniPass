<?php

namespace App\Http\Controllers;

use App\Domain\Ticketing\TicketWaitlist;
use App\Models\TicketCategory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class TicketWaitlistController extends Controller
{
    public function __invoke(Request $request, TicketCategory $category, TicketWaitlist $waitlist): JsonResponse
    {
        $data = $request->validate(['operation' => 'required|in:join,leave,claim,status', 'quantity' => 'required_if:operation,join|integer|min:1|max:50']);

        return response()->json($waitlist->execute((int) $this->authenticatedUser($request)->id, $category, $data['operation'], (int) ($data['quantity'] ?? 1)));
    }
}
