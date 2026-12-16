<?php

namespace App\Http\Controllers;

use App\Domain\Partners\PartnerKeys;
use App\Models\Event;
use App\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PartnerEventsController extends Controller
{
    public function __invoke(Request $request, Organization $organization, PartnerKeys $keys): JsonResponse
    {
        if (! $keys->matches($request->bearerToken(), (int) $organization->id)) {
            return response()->json(['message' => 'A valid partner key for this organization is required.'], 401)
                ->header('WWW-Authenticate', 'Bearer')->header('Cache-Control', 'no-store');
        }
        $filters = $request->validate(['after' => 'sometimes|integer|min:1', 'limit' => 'sometimes|integer|min:1|max:100']);
        $limit = (int) ($filters['limit'] ?? 25);
        $events = Event::query()->where('organization_id', $organization->id)->where('visibility', 'public')
            ->whereIn('status', ['published', 'registration_open', 'ongoing'])->where('ends_at', '>', now())
            ->when(isset($filters['after']), fn ($q) => $q->where('id', '>', (int) $filters['after']))
            ->orderBy('id')->limit($limit + 1)->get(['id', 'slug', 'title', 'venue', 'status', 'starts_at', 'ends_at']);
        $page = $events->take($limit);

        return response()->json([
            'organization' => $organization->slug, 'data' => $page,
            'next_after' => $events->count() > $limit ? $page->last()?->id : null,
        ])->header('Cache-Control', 'no-store');
    }
}
