<?php

namespace App\Http\Controllers;

use App\Models\AcademicProfile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

final class AcademicProfileController extends Controller
{
    public function show(Request $request): Response
    {
        $user = $this->authenticatedUser($request);
        $memberships = DB::table('memberships as m')->join('organizations as o', 'o.id', '=', 'm.organization_id')
            ->where(['m.user_id' => $user->id, 'm.status' => 'active', 'o.status' => 'active'])
            ->orderBy('o.name')->get(['o.name']);
        $response = Inertia::render('AcademicProfile', [
            'user' => $user->only('name'), 'profile' => AcademicProfile::details($user->id), 'memberships' => $memberships,
        ])->toResponse($request);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate(['programme' => 'present|nullable|string|max:120', 'study_year' => 'present|nullable|integer|min:1|max:12']);
        $user = $this->authenticatedUser($request);
        AcademicProfile::query()->updateOrCreate(['user_id' => $user->id], [
            'programme' => $data['programme'], 'study_year' => $data['study_year'] === null ? null : (string) $data['study_year'],
        ]);

        return response()->json(AcademicProfile::details($user->id))->header('Cache-Control', 'private, no-store');
    }
}
