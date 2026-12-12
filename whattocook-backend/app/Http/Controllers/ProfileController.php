<?php

namespace App\Http\Controllers;

use App\Models\HouseholdProfile;
use Illuminate\Http\Request;

class ProfileController extends Controller
{
    public function show(Request $request) { return response()->json($request->user()->profile()->firstOrCreate([])); }

    public function update(Request $request)
    {
        $data = $request->validate([
            'health_conditions' => 'sometimes|array|max:100', 'health_conditions.*' => 'string|max:255',
            'allergies' => 'sometimes|array|max:100', 'allergies.*' => 'string|max:255',
            'dietary_restrictions' => 'sometimes|array|max:100', 'dietary_restrictions.*' => 'string|max:255',
            'likes' => 'sometimes|array|max:100', 'likes.*' => 'string|max:255',
            'dislikes' => 'sometimes|array|max:100', 'dislikes.*' => 'string|max:255',
            'visible_to_family' => 'sometimes|array|max:20', 'visible_to_family.*' => 'boolean',
        ]);
        $profile = $request->user()->profile()->updateOrCreate([], $data);

        // A signed-in person's health and food rules have one source of truth.
        // Mirror changes into every linked household diner profile so family
        // recommendations cannot become less strict than personal planning.
        HouseholdProfile::where('user_id', $request->user()->id)->update($data);

        return response()->json($profile);
    }
}
