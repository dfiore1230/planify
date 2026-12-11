<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Role;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ApiTalentController extends Controller
{
    /**
     * Display a listing of talent.
     */
    public function index(Request $request)
    {
        $user = $request->user();

        $query = Role::where('type', 'talent')
            ->where('user_id', $user->id)
            ->orderBy('name');

        $talent = $query->get();

        return response()->json([
            'data' => $talent->map(function ($t) {
                return $this->formatTalent($t);
            })->values()->all(),
            'meta' => [
                'deprecated' => true,
                'replacement' => 'hosts',
            ],
        ]);
    }

    /**
     * Display the specified talent.
     */
    public function show(Request $request, $id)
    {
        return response()->json([
            'error' => 'Talent API is deprecated; use host resources',
            'replacement' => 'hosts',
        ], 410);
    }

    /**
     * Store a newly created talent.
     */
    public function store(Request $request)
    {
        return response()->json([
            'error' => 'Talent API is deprecated; use host resources',
            'replacement' => 'hosts',
        ], 410);
    }

    /**
     * Update the specified talent.
     */
    public function update(Request $request, $id)
    {
        return response()->json([
            'error' => 'Talent API is deprecated; use host resources',
            'replacement' => 'hosts',
        ], 410);
    }

    /**
     * Remove the specified talent.
     */
    public function destroy(Request $request, $id)
    {
        return response()->json([
            'error' => 'Talent API is deprecated; use host resources',
            'replacement' => 'hosts',
        ], 410);
    }

    /**
     * Format talent data for API response.
     */
    private function formatTalent(Role $talent): array
    {
        return [
            'id' => $talent->id,
            'name' => $talent->name,
            'email' => $talent->email,
            'phone' => $talent->phone,
            'website' => $talent->website,
            'description' => $talent->description,
            'address1' => $talent->address1,
            'address2' => $talent->address2,
            'city' => $talent->city,
            'state' => $talent->state,
            'postal_code' => $talent->postal_code,
            'country_code' => $talent->country_code,
            'timezone' => $talent->timezone,
            'subdomain' => $talent->subdomain,
            'profile_image_url' => $talent->profile_image_url,
            'header_image_url' => $talent->header_image_url,
            'background_image_url' => $talent->background_image_url,
            'created_at' => $talent->created_at?->toIso8601String(),
            'updated_at' => $talent->updated_at?->toIso8601String(),
        ];
    }
}
