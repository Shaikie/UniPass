<?php

namespace App\Http\Controllers;

use App\Domain\Organizations\OrganizationBranding;
use App\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class OrganizationBrandingController extends Controller
{
    public function __invoke(Request $request, Organization $organization, OrganizationBranding $branding): JsonResponse
    {
        $data = $request->validate([
            'public_label' => 'present|nullable|string|max:80',
            'palette' => ['required', Rule::in(OrganizationBranding::PALETTES)],
        ]);

        return response()->json($branding->update($organization, $this->authenticatedUser($request), $data['public_label'], $data['palette']));
    }
}
