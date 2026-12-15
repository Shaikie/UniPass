<?php

namespace App\Http\Controllers;

use App\Domain\Payments\SandboxCheckoutSettlement;
use App\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class SandboxSettlementController extends Controller
{
    public function propose(Request $request, Organization $organization, SandboxCheckoutSettlement $action): JsonResponse
    {
        $data = $request->validate([
            'reference' => 'required|string|regex:/^[a-zA-Z0-9_-]{1,80}$/D',
            'from' => 'required|date_format:Y-m-d',
            'to' => 'required|date_format:Y-m-d',
            'statement' => 'required|string|max:1000000',
            'scope' => 'sometimes|required|in:checkout,marketplace,institution',
        ]);

        return response()->json($action->propose($organization->id, $this->authenticatedUser($request)->id,
            $data['reference'], $data['from'], $data['to'], $data['statement'], $data['scope'] ?? 'checkout'), 201);
    }

    public function decide(Request $request, Organization $organization, int $batch, SandboxCheckoutSettlement $action): JsonResponse
    {
        $data = $request->validate(['decision' => 'required|in:approve,reject']);

        return response()->json($action->decide($organization->id, $this->authenticatedUser($request)->id, $batch, $data['decision'] === 'approve'));
    }
}
