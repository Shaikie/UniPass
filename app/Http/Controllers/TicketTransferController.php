<?php

namespace App\Http\Controllers;

use App\Domain\Ticketing\TransferTicket;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

final class TicketTransferController
{
    public function index(Request $request)
    {
        $user = $request->user();
        $offers = DB::table('ticket_transfers as x')->join('tickets as t', fn ($join) => $join->on('t.id', '=', 'x.ticket_id')->on('t.organization_id', '=', 'x.organization_id'))
            ->join('events as e', fn ($join) => $join->on('e.id', '=', 't.event_id')->on('e.organization_id', '=', 'x.organization_id'))
            ->where(fn ($q) => $q->where('x.to_user_id', $user->id)->orWhere('x.from_user_id', $user->id))
            ->where('x.status', 'pending')->where('x.expires_at', '>', now())
            ->orderByDesc('x.id')->limit(30)->get(['x.public_id', 'x.to_user_id', 'x.expires_at', 'e.title'])
            ->map(fn ($row) => ['id' => $row->public_id, 'incoming' => (int) $row->to_user_id === (int) $user->id, 'expires_at' => $row->expires_at, 'title' => $row->title]);

        return Inertia::render('TicketTransfers', ['user' => $user->only('name'), 'offers' => $offers]);
    }

    public function store(Request $request, string $ticket, TransferTicket $action)
    {
        $data = $request->validate(['email' => 'required|email|max:254']);

        return response()->json(['id' => $action->offer((int) $request->user()->id, $ticket, $data['email'])], 201);
    }

    public function update(Request $request, string $transfer, TransferTicket $action)
    {
        $data = $request->validate(['decision' => 'required|in:accept,decline,cancel']);

        return response()->json(['status' => $action->respond((int) $request->user()->id, $transfer, $data['decision'])]);
    }
}
