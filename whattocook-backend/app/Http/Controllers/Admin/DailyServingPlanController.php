<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\HouseholdProfile;
use App\Services\DailyServingPlanner;
use App\Services\UsdaFoodDataService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class DailyServingPlanController extends Controller
{
    public function index(): View
    {
        return view('admin.nutrition.daily-plan', ['profiles' => HouseholdProfile::orderBy('name')->get()]);
    }

    public function store(Request $request, DailyServingPlanner $planner, UsdaFoodDataService $usda): JsonResponse
    {
        $data = $request->validate([
            'profile_id' => ['nullable', 'integer', 'exists:household_profiles,id'],
            'age' => ['nullable', 'integer', 'min:18', 'max:120', 'required_without:profile_id'],
            'sex' => ['nullable', 'in:male,female', 'required_without:profile_id'],
            'weight_kg' => ['nullable', 'numeric', 'gt:0', 'max:500', 'required_without:profile_id'],
            'height_cm' => ['nullable', 'numeric', 'gt:0', 'max:250', 'required_without:profile_id'],
            'activity_level' => ['nullable', 'string', 'max:50'],
            'goal' => ['nullable', 'string', 'max:50'],
            'health_conditions' => ['nullable', 'string', 'max:500'],
            'foods' => ['nullable', 'array'],
            'foods.*.nutrition_food_id' => ['nullable', 'integer', 'exists:nutrition_foods,id'],
            'foods.*.fdc_id' => ['nullable', 'integer', 'min:1'],
            'foods.*.serving_size_g' => ['nullable', 'numeric', 'gt:0', 'max:5000'],
        ]);

        $profile = ! empty($data['profile_id']) ? HouseholdProfile::findOrFail($data['profile_id']) : null;
        $profileAge = $profile?->birth_date?->age;
        if ($profileAge !== null && $profileAge < 18) {
            throw ValidationException::withMessages(['profile_id' => ['The Daily Serving Plan is available for adults only.']]);
        }

        $resolved = [
            'age' => filled($data['age'] ?? null) ? $data['age'] : $profileAge,
            'sex' => filled($data['sex'] ?? null) ? $data['sex'] : strtolower((string) $profile?->sex),
            'weight_kg' => filled($data['weight_kg'] ?? null) ? $data['weight_kg'] : $profile?->weight_kg,
            'height_cm' => filled($data['height_cm'] ?? null) ? $data['height_cm'] : $profile?->height_cm,
        ];
        Validator::make($resolved, [
            'age' => ['required', 'integer', 'min:18', 'max:120'],
            'sex' => ['required', 'in:male,female'],
            'weight_kg' => ['required', 'numeric', 'gt:0', 'max:500'],
            'height_cm' => ['required', 'numeric', 'gt:0', 'max:250'],
        ])->validate();
        foreach (['age', 'sex', 'weight_kg', 'height_cm'] as $field) {
            $data[$field] = $resolved[$field];
        }
        foreach (['activity_level', 'goal'] as $field) {
            if (! filled($data[$field] ?? null) && filled($profile?->{$field})) {
                $data[$field] = $profile->{$field};
            }
        }
        if (is_string($data['health_conditions'] ?? null)) {
            $data['health_conditions'] = array_values(array_filter(array_map('trim', explode(',', $data['health_conditions']))));
        }
        if (! is_array($data['health_conditions'] ?? null)) {
            $data['health_conditions'] = $profile?->health_conditions ?? [];
        }
        if ($profile?->health_condition && $profile->health_condition !== 'none') {
            $data['health_conditions'][] = $profile->health_condition;
        }

        foreach ($data['foods'] ?? [] as &$food) {
            if (! empty($food['fdc_id'])) {
                $food['nutrition_food_id'] = $usda->cacheFood((int) $food['fdc_id'])->id;
            }
        }
        unset($food);

        return response()->json($planner->plan($data));
    }
}
