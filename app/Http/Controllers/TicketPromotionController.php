<?php

namespace App\Http\Controllers;

use App\Domain\Audit\AuditRecorder;
use App\Domain\Organizations\OrganizationAuthorization;
use App\Domain\Ticketing\TicketPromotions;
use App\Models\Event;
use App\Models\TicketCategory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class TicketPromotionController extends Controller
{
    public function quote(Request $request, TicketCategory $category, TicketPromotions $promotions): JsonResponse
    {
        $event = $category->event;
        abort_unless($event && DB::table('memberships')->where([
            'organization_id' => $event->organization_id, 'user_id' => $this->authenticatedUser($request)->id, 'status' => 'active',
        ])->exists(), 403);
        $data = $request->validate(['quantity' => 'required|integer|min:1|max:50', 'code' => 'required|string|regex:/^[a-zA-Z0-9_-]{3,32}$/D']);

        return response()->json(collect($promotions->quote($category, (int) $data['quantity'], $data['code']))
            ->only(['total_minor', 'discount_minor', 'fee_minor', 'currency']));
    }

    public function manage(Request $request, Event $event, OrganizationAuthorization $authorization, AuditRecorder $audit): Response
    {
        abort_unless($authorization->forOrganization((int) $event->organization_id, $this->authenticatedUser($request)->id, 'events.manage'), 403);
        $data = $request->validate([
            'code' => 'required|string|regex:/^[a-zA-Z0-9_-]{3,32}$/D', 'operation' => 'required|in:create,disable',
            'basis_points' => 'required_if:operation,create|integer|min:1|max:10000',
            'max_orders' => 'required_if:operation,create|integer|min:1|max:10000',
            'starts_at' => 'required_if:operation,create|date', 'expires_at' => 'required_if:operation,create|date|after:starts_at|after:now',
        ]);

        return DB::transaction(function () use ($event, $data, $audit) {
            Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            $keys = ['organization_id' => $event->organization_id, 'event_id' => $event->id, 'code' => strtoupper($data['code'])];
            $query = DB::table('ticket_promotions')->where($keys);
            $current = $query->lockForUpdate()->first();
            if ($data['operation'] === 'disable') {
                abort_unless($current !== null, 404);
                $query->update(['active' => false, 'updated_at' => now()]);
                $audit->record('ticket_promo.disabled', 'ticket_promotion', $current->id, null, ['event_id' => $event->id], (int) $event->organization_id);

                return response()->noContent();
            }
            abort_if($current !== null, 409, __('This code already exists for this event.'));
            $id = DB::table('ticket_promotions')->insertGetId([...$keys, 'basis_points' => $data['basis_points'], 'max_orders' => $data['max_orders'],
                'starts_at' => Carbon::parse($data['starts_at'])->utc(),
                'expires_at' => Carbon::parse($data['expires_at'])->utc(), 'created_at' => now(), 'updated_at' => now()]);
            $audit->record('ticket_promo.created', 'ticket_promotion', $id, null, ['event_id' => $event->id], (int) $event->organization_id);

            return response()->json(['id' => $id, 'code' => $keys['code']], 201);
        }, 3);
    }
}
