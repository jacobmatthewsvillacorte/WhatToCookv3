<?php

namespace App\Http\Controllers;

use App\Models\FamilyMember;
use App\Models\HouseholdProfile;
use App\Models\MealHistory;
use App\Models\MealPlan;
use App\Models\PantryItem;
use App\Models\Profile;
use App\Services\FoodSafetyTaxonomy;
use App\Services\ChildMealPlanner;
use App\Models\Recipe;
use App\Models\ShoppingList;
use App\Services\RecipeNutritionService;
use App\Services\RecipeMatcher;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MealPlanController extends Controller
{
    use \App\Http\Controllers\Concerns\AuthorisesFamilyAccess;
    use \App\Http\Controllers\Concerns\PlansForHousehold;

    public function __construct(
        private readonly FoodSafetyTaxonomy $foodSafety,
        private readonly ChildMealPlanner $childPlanner,
    ) {}
    public function nutritionSummary(Request $request, RecipeNutritionService $nutrition)
    {
        $filters = $request->validate([
            'family_id' => 'nullable|integer|exists:families,id',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
        ]);
        if (($filters['family_id'] ?? null) !== null) {
            $this->canUseFamily($request, $filters['family_id']);
        }

        $plans = $this->visibleTo($request)
            ->when(array_key_exists('family_id', $filters), fn ($query) => $filters['family_id'] === null ? $query->whereNull('family_id') : $query->where('family_id', $filters['family_id']))
            ->when($filters['start_date'] ?? null, fn ($query, $date) => $query->whereDate('planned_date', '>=', $date))
            ->when($filters['end_date'] ?? null, fn ($query, $date) => $query->whereDate('planned_date', '<=', $date))
            ->with('recipe.ingredients.nutritionFood')->orderBy('planned_date')->get();
        $totals = array_fill_keys(['calories', 'protein', 'carbs', 'fat', 'fiber', 'sodium', 'sugar'], 0.0);
        $byDate = [];
        $incomplete = [];
        foreach ($plans as $plan) {
            $recipeNutrition = $nutrition->calculate($plan->recipe);
            $scale = $this->servingEquivalent($plan) / max(1, $recipeNutrition['servings']);
            $date = $plan->planned_date->toDateString();
            $byDate[$date] ??= array_fill_keys(array_keys($totals), 0.0);
            foreach ($totals as $key => $_) {
                $amount = $recipeNutrition['totals'][$key] * $scale;
                $totals[$key] += $amount;
                $byDate[$date][$key] += $amount;
            }
            // A plan total is only safe to call complete when every included
            // ingredient and every displayed nutrient is covered.  A food can
            // be linked and measurable while still lacking (for example)
            // sodium or fibre in its source record.
            if (! $recipeNutrition['is_nutrition_complete']) {
                $incomplete[] = [
                    'meal_plan_id' => $plan->id,
                    'recipe_id' => $plan->recipe_id,
                    'data_status' => $recipeNutrition['data_status'],
                    'unmatched_ingredients' => $recipeNutrition['unmatched_ingredients'],
                    'unknown_nutrients' => $recipeNutrition['unknown_nutrients'],
                ];
            }
        }
        $round = fn (array $values) => collect($values)->map(fn ($value) => round($value, 2))->all();

        return response()->json([
            'meal_count' => $plans->count(),
            'totals' => $round($totals),
            'by_date' => collect($byDate)->map($round),
            'incomplete_meals' => $incomplete,
            'is_nutrition_complete' => $incomplete === [],
            'data_status' => $incomplete === [] ? 'complete' : 'incomplete',
            'disclaimer' => 'Nutrition is an estimate from linked food records, not medical advice. Do not use incomplete totals for medical decisions.',
        ]);
    }

    public function index(Request $request, RecipeMatcher $matcher)
    {
        $filters = $request->validate([
            'family_id' => 'nullable|integer|exists:families,id',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
        ]);
        if (array_key_exists('family_id', $filters) && $filters['family_id'] !== null) {
            $this->canUseFamily($request, $filters['family_id']);
        }

        $plans = $this->visibleTo($request)
            ->when(array_key_exists('family_id', $filters), fn ($query) => $filters['family_id'] === null ? $query->whereNull('family_id') : $query->where('family_id', $filters['family_id']))
            ->when($filters['start_date'] ?? null, fn ($query, $date) => $query->whereDate('planned_date', '>=', $date))
            ->when($filters['end_date'] ?? null, fn ($query, $date) => $query->whereDate('planned_date', '<=', $date))
            ->with('recipe.ingredients')->orderBy('planned_date')->orderBy('meal_type')->orderBy('dish_order')->get();

        $pantryByFamily = collect($plans->pluck('family_id')->filter()->unique()->all())
            ->mapWithKeys(fn ($familyId) => [$familyId => PantryItem::where('family_id', $familyId)->whereIn('freshness_status', ['fresh', 'review'])->get()]);
        $personalPantry = PantryItem::where('user_id', $request->user()->id)->whereNull('family_id')->whereIn('freshness_status', ['fresh', 'review'])->get();

        $structure = app(\App\Services\MealStructurePlanner::class);
        $bySlot = $plans->groupBy(fn (MealPlan $plan) => ($plan->family_id ?? 'u'.$plan->user_id).'|'.$plan->planned_date->toDateString().'|'.$plan->meal_type);
        $payload = $plans->map(function (MealPlan $plan) use ($request, $matcher, $pantryByFamily, $personalPantry, $structure, $bySlot) {
            if ($plan->completed_at) {
                $readiness = 'cooked';
                $canCook = false;
            } else {
                $pantry = $plan->family_id ? ($pantryByFamily[$plan->family_id] ?? collect()) : $personalPantry;
                $match = $matcher->match($plan->recipe, $pantry, $this->servingEquivalent($plan));
                $ingredients = $this->preflightIngredients($match);
                $canCook = $ingredients->whereIn('status', ['low_stock', 'missing', 'needs_review'])->isEmpty();
                $readiness = $canCook ? 'ready' : 'attention';
            }

            $slotKey = ($plan->family_id ?? 'u'.$plan->user_id).'|'.$plan->planned_date->toDateString().'|'.$plan->meal_type;

            return $plan->toArray() + [
                'readiness_status' => $readiness,
                'can_cook_from_pantry' => $canCook,
                // How much of this dish to cook (the people's portions x this dish's share), and a plain verdict on the whole slot.
                'cook_servings' => round($this->servingEquivalent($plan), 1),
                'slot_balance' => $structure->balance($this->peopleEquivalent($plan), $bySlot[$slotKey]),
            ];
        });

        return response()->json($payload);
    }

    public function store(Request $request)
    {
        // Another dish in a household meal that already has one is eaten by the SAME people, so it takes the main
        // dish's diners (and is safety-checked against all of them), not whatever the request says.
        $slotDate = $request->input('planned_date');
        $slotType = $request->input('meal_type');
        $slotFamily = $request->filled('family_id') ? (int) $request->input('family_id') : null;
        if ($slotFamily && is_string($slotDate) && preg_match('/^\d{4}-\d{2}-\d{2}/', $slotDate) && is_string($slotType)) {
            $main = $this->slotPlans($request, $slotFamily, substr($slotDate, 0, 10), $slotType)->first();
            if ($main) {
                $request->merge(['diner_profile_ids' => $main->diner_profile_ids ?? [], 'servings' => $request->input('servings', $main->servings)]);
            }
        }
        $data = $this->data($request);
        $this->assertNoPersonalDinerConflict($data['family_id'] ?? null, $data['diner_profile_ids'] ?? [], $data['planned_date'], $data['meal_type']);

        // The count check and the insert happen together under a lock, so two quick taps cannot make a 5th dish.
        $plan = DB::transaction(function () use ($request, $data) {
            // A slot that already has a dish gets another one (up to the limit); rice and the automatic side stay with the main dish.
            $existingDishes = app(\App\Services\MealStructurePlanner::class)->slotPlans($request->user()->id, $data['family_id'] ?? null, $data['planned_date'], $data['meal_type'], lock: true);
            if ($existingDishes->isNotEmpty()) {
                $max = (int) config('meal_portions.max_dishes', 4);
                abort_if($existingDishes->count() >= $max, 422, "A meal can have at most {$max} dishes. Remove one before adding another.");
                $main = $existingDishes->first();
                $data = array_merge($data, [
                    'dish_order' => (int) $existingDishes->max('dish_order') + 1, 'include_carb' => false, 'carb_side' => null, 'secondary_dish' => ($data['family_id'] ?? null) ? false : null,
                    'serving_equivalents' => $main->serving_equivalents, 'child_meal_plan' => $main->child_meal_plan,
                ]);
            }
            $plan = MealPlan::create($data + ['user_id' => $request->user()->id]);
            $this->rebalanceSlot($request, $plan->family_id, $plan->planned_date->toDateString(), $plan->meal_type);

            return $plan;
        });

        return response()->json($plan->fresh(), 201);
    }

    public function update(Request $request, MealPlan $mealPlan)
    {
        $this->owns($request, $mealPlan);
        $this->assertCanChangeDraft($request, $mealPlan);
        abort_if($mealPlan->completed_at, 422, 'A cooked meal cannot be changed. Create a new meal instead.');
        $this->rejectScopeChange($request, $mealPlan->family_id);
        $data = $this->data($request, true, $mealPlan);
        $this->assertNoPersonalDinerConflict(
            $data['family_id'] ?? $mealPlan->family_id,
            $data['diner_profile_ids'] ?? $mealPlan->diner_profile_ids ?? [],
            $data['planned_date'] ?? $mealPlan->planned_date->toDateString(),
            $data['meal_type'] ?? $mealPlan->meal_type,
            $mealPlan->id,
        );
        $before = [$mealPlan->family_id, $mealPlan->planned_date->toDateString(), $mealPlan->meal_type];
        $data = $this->placeInNewSlot($request, $mealPlan, $data);
        $mealPlan->update($data);
        $mealPlan->refresh();
        $this->rebalanceSlot($request, $mealPlan->family_id, $mealPlan->planned_date->toDateString(), $mealPlan->meal_type);
        if ($before !== [$mealPlan->family_id, $mealPlan->planned_date->toDateString(), $mealPlan->meal_type]) {
            $this->rebalanceSlot($request, ...$before); // the dish left its old slot
        }

        return response()->json($mealPlan->fresh());
    }

    public function destroy(Request $request, MealPlan $mealPlan)
    {
        $this->owns($request, $mealPlan);
        $this->assertCanChangeDraft($request, $mealPlan);
        abort_if($mealPlan->completed_at, 422, 'A cooked meal cannot be removed because it is part of meal history.');
        $slot = [$mealPlan->family_id, $mealPlan->planned_date->toDateString(), $mealPlan->meal_type];
        $wasMain = (int) $mealPlan->dish_order === 1;
        $carb = $mealPlan->only(['include_carb', 'carb_choice', 'carb_side', 'secondary_dish', 'estimated_carbs', 'diabetic_friendly_note']);
        $mealPlan->delete();
        $this->rebalanceSlot($request, ...$slot); // renumbers the remaining dishes and rescales the amounts
        // Rice and the side dish belong to the main dish: when it goes, the next dish takes them over.
        if ($wasMain && ($carb['include_carb'] || $carb['carb_side'])) {
            $newMain = $this->slotPlans($request, $slot[0], $slot[1], $slot[2])->first();
            if ($newMain && ! $newMain->include_carb && $newMain->carb_side === null) {
                $newMain->forceFill($carb)->save();
            }
        }

        return response()->noContent();
    }

    /**
     * When a dish is moved to another day or meal: it may not push that meal past the limit, and it becomes an extra
     * dish (no rice, no automatic side, the same diners as the dish already there) or, in an empty meal, the main dish.
     */
    private function placeInNewSlot(Request $request, MealPlan $plan, array $data): array
    {
        $date = $data['planned_date'] ?? $plan->planned_date->toDateString();
        $type = $data['meal_type'] ?? $plan->meal_type;
        if ($date === $plan->planned_date->toDateString() && $type === $plan->meal_type) {
            return $data;
        }
        $others = $this->slotPlans($request, $plan->family_id, substr($date, 0, 10), $type)->reject(fn (MealPlan $other) => $other->id === $plan->id)->values();
        if ($others->isEmpty()) {
            // First dish of an empty meal: it is the main dish, so it gets rice back if it had none as an extra.
            return $data + ['dish_order' => 1] + ((int) $plan->dish_order > 1 ? ['include_carb' => true] : []);
        }
        $max = (int) config('meal_portions.max_dishes', 4);
        abort_if($others->count() >= $max, 422, "That meal already has {$max} dishes. Remove one first.");
        $main = $others->first();
        if ($plan->family_id) {
            // It is now eaten by the diners of the dish already there: it must be safe for all of them.
            $recipeId = $data['recipe_id'] ?? $plan->recipe_id;
            $dinerIds = $main->diner_profile_ids ?? [];
            if (! $this->safeRecipesFor($request, $plan->family_id, $dinerIds, Carbon::parse($date))->contains('id', $recipeId)
                && ! $this->conflictIsOnlyLowSugar($request, $plan->family_id, $dinerIds, Carbon::parse($date), $recipeId, $plan)) {
                throw ValidationException::withMessages(['recipe_id' => [$this->conflictMessage($request, $plan->family_id, $dinerIds, Carbon::parse($date), $recipeId)]]);
            }
            $data['diner_profile_ids'] = $dinerIds;
        }

        return array_merge($data, [
            'dish_order' => (int) $others->max('dish_order') + 1, 'include_carb' => false, 'carb_side' => null, 'secondary_dish' => $plan->family_id ? false : null,
            'serving_equivalents' => $main->serving_equivalents, 'child_meal_plan' => $main->child_meal_plan, 'servings' => $main->servings,
        ]);
    }

    /** The dishes of one meal slot (scheduled and cooked ones; drafts belong to a batch under review), main dish first. */
    private function slotPlans(Request $request, ?int $familyId, string $date, string $mealType)
    {
        return app(\App\Services\MealStructurePlanner::class)->slotPlans($request->user()->id, $familyId, $date, $mealType);
    }

    /** After a dish is added, removed, moved or edited: number the dishes 1..n and give each its share of the meal. */
    private function rebalanceSlot(Request $request, ?int $familyId, string $date, string $mealType): void
    {
        app(\App\Services\MealStructurePlanner::class)->rebalanceSlot($request->user()->id, $familyId, $date, $mealType);
    }

    public function show(Request $request, MealPlan $mealPlan)
    {
        $this->owns($request, $mealPlan);
        $this->assertSavedMeal($mealPlan);

        return response()->json($mealPlan->load('recipe.ingredients'));
    }

    public function complete(Request $request, MealPlan $mealPlan, RecipeMatcher $matcher)
    {
        $this->owns($request, $mealPlan);
        $this->assertSavedMeal($mealPlan);
        abort_if($mealPlan->completed_at, 422, 'This meal has already been cooked.');
        $completion = $request->validate(['notes' => 'sometimes|nullable|string|max:5000']);
        $plan = DB::transaction(function () use ($mealPlan, $request, $matcher, $completion) {
            $mealPlan = MealPlan::query()->lockForUpdate()->findOrFail($mealPlan->id);
            $this->assertSavedMeal($mealPlan);
            abort_if($mealPlan->completed_at, 422, 'This meal has already been cooked.');
            $mealPlan->load('recipe.ingredients');
            $pantry = $this->pantryQueryForPlan($request, $mealPlan)->lockForUpdate()->get();
            $match = $matcher->match($mealPlan->recipe, $pantry, $this->servingEquivalent($mealPlan));
            $ingredients = $this->preflightIngredients($match);
            $notReady = $ingredients->whereIn('status', ['low_stock', 'missing', 'needs_review']);
            if ($notReady->isNotEmpty()) {
                throw ValidationException::withMessages(['pantry' => ['Review missing or unmeasurable ingredients before deducting pantry stock.']]);
            }
            $consumed = [];
            foreach ($ingredients as $ingredient) {
                if ($ingredient['is_staple'] ?? false) {
                    continue; // staples are never deducted
                }
                $needed = (float) $ingredient['required_quantity'];
                foreach ($matcher->matchingPantryItemsFor($ingredient['name'], $ingredient['unit'], $pantry) as $item) {
                    if ($needed <= 0) {
                        break;
                    }
                    $available = $matcher->quantityInUnit($item, $ingredient['unit']);
                    $usedInRecipeUnit = min($needed, $available);
                    if ($usedInRecipeUnit <= 0) {
                        continue;
                    }
                    $usedFromItem = $matcher->quantityFromUnit($usedInRecipeUnit, $ingredient['unit'], $item);
                    $remaining = max(0, round((float) $item->quantity_value - $usedFromItem, 3));
                    $consumed[] = [
                        'pantry_item_id' => $item->id,
                        'quantity' => round($usedFromItem, 3),
                        'unit' => $item->unit,
                        'recipe_quantity' => round($usedInRecipeUnit, 3),
                        'recipe_unit' => $ingredient['unit'],
                    ];
                    $item->update([
                        'quantity_value' => $remaining,
                        'quantity' => (string) $remaining,
                        'last_used_quantity' => $usedFromItem,
                        'previous_freshness_status' => $item->freshness_status,
                        'freshness_status' => $remaining <= 0 ? 'used' : $item->freshness_status,
                    ]);
                    $needed = max(0, $needed - $usedInRecipeUnit);
                }
                if ($needed > 0.0005) {
                    throw ValidationException::withMessages(['pantry' => ["Not enough {$ingredient['name']} to cook this meal."]]);
                }
            }
            $mealPlan->update([
                'completed_at' => now(),
                'completion_method' => 'pantry_deducted',
                'consumed_items' => $consumed,
                'status' => 'completed',
            ]);
            $this->recordMealHistory($request, $mealPlan, $completion['notes'] ?? null);

            return $mealPlan->fresh()->load('recipe.ingredients');
        });

        return response()->json(['meal_plan' => $plan, 'message' => 'Meal cooked and pantry stock deducted.']);
    }

    /**
     * Preview the exact ingredients and quantities required for this planned
     * meal before the user decides whether pantry stock should be deducted.
     */
    public function preflight(Request $request, MealPlan $mealPlan, RecipeMatcher $matcher)
    {
        $this->owns($request, $mealPlan);
        $this->assertSavedMeal($mealPlan);
        $mealPlan->load('recipe.ingredients');
        $match = $matcher->match(
            $mealPlan->recipe,
            $this->pantryForPlan($request, $mealPlan),
            $this->servingEquivalent($mealPlan),
            $this->swapBlockedTerms($request, $mealPlan->family_id, $mealPlan->diner_profile_ids ?? []),
        );
        $ingredients = $this->preflightIngredients($match);
        $byStatus = collect(['ready', 'low_stock', 'missing', 'needs_review'])
            ->mapWithKeys(fn (string $status) => [$status => $ingredients->where('status', $status)->values()]);

        return response()->json([
            'meal_plan' => [
                'id' => $mealPlan->id,
                'family_id' => $mealPlan->family_id,
                'planned_date' => $mealPlan->planned_date->toDateString(),
                'meal_type' => $mealPlan->meal_type,
                'servings' => $mealPlan->servings,
                'dish_order' => $mealPlan->dish_order,
                'portion_share' => $mealPlan->portion_share,
                'cook_servings' => round($this->servingEquivalent($mealPlan), 1),
                'diner_profile_ids' => $mealPlan->diner_profile_ids ?? [],
                'status' => $mealPlan->status,
                'completion_method' => $mealPlan->completion_method,
            ],
            'recipe' => $mealPlan->recipe,
            'diners' => $this->dinersForPlan($request, $mealPlan),
            'pantry_scope' => $mealPlan->family_id ? 'family' : 'personal',
            'can_cook_from_pantry' => $byStatus['low_stock']->isEmpty() && $byStatus['missing']->isEmpty() && $byStatus['needs_review']->isEmpty(),
            'can_mark_cooked_without_deduction' => ! $mealPlan->completed_at,
            'match_percentage' => $match['match_percentage'],
            'ingredients' => $ingredients,
            'ingredients_by_status' => $byStatus,
        ]);
    }

    /**
     * Record an externally supplied meal (for example, ingredients bought but
     * not entered into the app) without changing any pantry quantities.
     */
    public function completeWithoutDeduction(Request $request, MealPlan $mealPlan)
    {
        $this->owns($request, $mealPlan);
        $this->assertSavedMeal($mealPlan);
        abort_if($mealPlan->completed_at, 422, 'This meal has already been cooked.');

        $completion = $request->validate(['notes' => 'sometimes|nullable|string|max:5000']);
        $plan = DB::transaction(function () use ($request, $mealPlan, $completion) {
            $mealPlan = MealPlan::query()->lockForUpdate()->findOrFail($mealPlan->id);
            $this->assertSavedMeal($mealPlan);
            abort_if($mealPlan->completed_at, 422, 'This meal has already been cooked.');
            $mealPlan->update([
                'completed_at' => now(),
                'consumed_items' => [],
                'completion_method' => 'without_pantry_deduction',
                'status' => 'completed',
            ]);
            $this->recordMealHistory($request, $mealPlan, $completion['notes'] ?? null);

            return $mealPlan->fresh()->load('recipe.ingredients');
        });

        return response()->json([
            'meal_plan' => $plan,
            'message' => 'Meal marked as cooked; pantry stock was not deducted.',
        ]);
    }

    /** Add only this meal's scaled shortages to its personal or shared list. */
    public function addShortagesToShoppingList(Request $request, MealPlan $mealPlan, RecipeMatcher $matcher, \App\Services\ShoppingListAggregationService $shopping)
    {
        $this->owns($request, $mealPlan);
        $this->assertSavedMeal($mealPlan);
        $mealPlan->load('recipe.ingredients');
        // Ingredient name => the swap the cook chose for it. Only swaps the server itself would offer for these diners are accepted.
        $swaps = collect($request->validate(['swaps' => 'nullable|array|max:100', 'swaps.*' => 'string|max:255'])['swaps'] ?? [])
            ->mapWithKeys(fn ($swap, $original) => [mb_strtolower(trim((string) $original)) => mb_strtolower(trim($swap))]);
        $match = $matcher->match(
            $mealPlan->recipe,
            $this->pantryForPlan($request, $mealPlan),
            $this->servingEquivalent($mealPlan),
            $swaps->isEmpty() ? null : $this->swapBlockedTerms($request, $mealPlan->family_id, $mealPlan->diner_profile_ids ?? []),
        );
        $ingredients = $this->preflightIngredients($match);
        $needsReview = $ingredients->where('status', 'needs_review')->values();
        $fromPantry = [];
        $items = $ingredients->whereIn('status', ['low_stock', 'missing'])->map(function (array $ingredient) use ($request, $mealPlan, $shopping, $swaps, &$fromPantry) {
            $swap = $swaps->get(mb_strtolower(trim($ingredient['name'])));
            if ($swap === null) {
                return $shopping->add($request->user()->id, $mealPlan->family_id, $ingredient['name'], $ingredient['missing_quantity'], $ingredient['unit'] ?? null);
            }
            $option = collect($ingredient['substitute_options'] ?? [])->first(fn (array $option) => mb_strtolower($option['name']) === $swap);
            abort_if($option === null, 422, "\"{$swap}\" is not a safe swap for {$ingredient['name']}.");
            if ($option['in_pantry']) {
                $fromPantry[] = $option['name']; // already in the pantry: nothing to buy

                return null;
            }

            return $shopping->add($request->user()->id, $mealPlan->family_id, $option['name'], $option['amount'], $option['unit']);
        })->filter()->values();
        $swapNote = $fromPantry ? ' '.ucfirst(implode(', ', array_unique($fromPantry))).' is already in your pantry, so it was not added.' : '';

        return response()->json([
            'items' => $items,
            'needs_review' => $needsReview,
            'message' => ($items->isEmpty()
                ? 'No measurable shortages were added to the shopping list.'
                : 'Meal shortages were added to the shopping list.').$swapNote,
        ], 201);
    }

    private function data(Request $request, bool $partial = false, ?MealPlan $existing = null): array
    {
        $p = $partial ? 'sometimes|' : 'required|';
        $data = $request->validate([
            'recipe_id' => $p.'exists:recipes,id', 'planned_date' => $p.'date', 'meal_type' => $p.'string|in:breakfast,lunch,dinner',
            'family_id' => 'nullable|exists:families,id', 'servings' => ($partial ? 'sometimes|' : 'nullable|').'integer|min:1|max:100',
            'diner_profile_ids' => 'sometimes|nullable|array', 'diner_profile_ids.*' => 'integer|distinct',
            'carb_choice' => 'sometimes|string|in:white_rice,brown_rice,quinoa,sweet_potato,potato,corn', 'include_carb' => 'sometimes|boolean',
            'carb_side' => 'sometimes|array',
            'carb_side.default' => 'required_with:carb_side|string|max:255',
            'carb_side.optional' => 'required_with:carb_side|boolean',
            'carb_side.per_member' => 'required_with:carb_side|array',
            'carb_side.per_member.*.member_profile_id' => 'required|integer|exists:household_profiles,id',
            'carb_side.per_member.*.member' => 'required|string|max:255',
            'carb_side.per_member.*.carb' => 'required|string|max:500',
            'carb_side.per_member.*.optional' => 'required|boolean',
            'carb_side.per_member.*.diabetic_friendly' => 'required|boolean',
            'carb_side.per_member.*.included' => 'sometimes|boolean',
            // The cook sets how much of the people's portions this dish is cooked for (null = back to the suggestion).
            'portion_share' => 'sometimes|nullable|numeric|min:0.2|max:2',
        ]);
        if (array_key_exists('portion_share', $data)) {
            $data['portion_custom'] = $data['portion_share'] !== null;
        }
        $familyId = $data['family_id'] ?? $existing?->family_id;
        $this->canUseFamily($request, $familyId);
        if (array_key_exists('diner_profile_ids', $data)) {
            $data['diner_profile_ids'] = $this->validatedDiners($familyId, $data['diner_profile_ids'] ?? []);
        }
        $selectedDiners = $data['diner_profile_ids'] ?? $existing?->diner_profile_ids ?? [];
        if ($familyId) {
            $profiles = HouseholdProfile::selectableForFamily($familyId)->whereIn('id', $selectedDiners)->get();
            $carbSide = $this->lowSugar()->carbSide($profiles, $data['carb_choice'] ?? $existing?->carb_choice ?? 'white_rice');
            $previous = collect($existing?->carb_side['per_member'] ?? [])->keyBy('member_profile_id');
            $requested = array_key_exists('carb_side', $data) ? collect($data['carb_side']['per_member'])->keyBy('member_profile_id') : collect();
            if ($requested->keys()->diff($selectedDiners)->isNotEmpty()) {
                throw ValidationException::withMessages(['carb_side' => ['Carb choices must belong to the selected diners.']]);
            }
            foreach ($carbSide['per_member'] as &$memberOption) {
                $requestedOption = $requested[$memberOption['member_profile_id']] ?? null;
                $previousOption = $previous[$memberOption['member_profile_id']] ?? null;
                if (isset($requestedOption['included'])) {
                    $memberOption['included'] = $requestedOption['included'];
                } elseif (isset($previousOption['included'])) {
                    $memberOption['included'] = $previousOption['included'];
                }
            }
            unset($memberOption);
            $data['carb_side'] = $carbSide;
            if (array_key_exists('recipe_id', $data) || ! $existing?->estimated_carbs) {
                $selectedRecipe = Recipe::find($data['recipe_id'] ?? $existing?->recipe_id);
                $data['estimated_carbs'] = $selectedRecipe?->carbs === null
                    ? 'Unavailable from current recipe nutrition data; selected carb side is not included.'
                    : 'Main dish estimate: about '.$selectedRecipe->carbs.' g per serving; selected carb side is not included.';
            }
            $data['diabetic_friendly_note'] = $this->lowSugar()->diabeticFriendlyNote($profiles);
        }
        // Changing a shared meal's date or diners can change its child-safety
        // and dietary eligibility even when the recipe itself is unchanged.
        $mustRecheckRecipe = array_key_exists('recipe_id', $data)
            || ($familyId && (array_key_exists('planned_date', $data) || array_key_exists('diner_profile_ids', $data)));
        if ($mustRecheckRecipe) {
            $recipeId = $data['recipe_id'] ?? $existing?->recipe_id;
            $isSafe = $this->safeRecipesFor(
                $request,
                $familyId,
                $data['diner_profile_ids'] ?? $existing?->diner_profile_ids ?? [],
                Carbon::parse($data['planned_date'] ?? $existing?->planned_date ?? now()),
            )->contains('id', $recipeId);
            if (! $isSafe && ! $this->conflictIsOnlyLowSugar($request, $familyId, $data['diner_profile_ids'] ?? $existing?->diner_profile_ids ?? [], Carbon::parse($data['planned_date'] ?? $existing?->planned_date ?? now()), $recipeId, $existing)) {
                throw ValidationException::withMessages(['recipe_id' => [$this->conflictMessage(
                    $request,
                    $familyId,
                    $data['diner_profile_ids'] ?? $existing?->diner_profile_ids ?? [],
                    Carbon::parse($data['planned_date'] ?? $existing?->planned_date ?? now()),
                    $recipeId,
                )]]);
            }
        }
        if (! $partial && ! array_key_exists('servings', $data)) {
            $data['servings'] = max(1, count($data['diner_profile_ids'] ?? []));
        }

        return $data;
    }

    /**
     * The low-sugar / diabetic rule is health guidance, not an allergy: when it is the ONLY thing the recipe fails,
     * the cook can go ahead after an explicit "cook it anyway" (acknowledge_health_warning). Allergies, diets and
     * the young-child rule stay hard blocks. Returns true when the request may continue.
     */
    private function conflictIsOnlyLowSugar(Request $request, ?int $familyId, array $dinerIds, Carbon $mealDate, mixed $recipeId, ?MealPlan $existing = null): bool
    {
        $stillSafe = $this->safeRecipesFor($request, $familyId, $dinerIds, $mealDate, enforceLowSugar: false)->contains('id', $recipeId);
        if (! $stillSafe) {
            return false;
        }
        // Editing a meal that was already planned with this same recipe (the cook confirmed the warning then):
        // changing its servings or time must not ask again, or the meal could never be edited.
        if ($existing && (int) $existing->recipe_id === (int) $recipeId) {
            return true;
        }
        if ($request->boolean('acknowledge_health_warning')) {
            return true;
        }
        throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
            'message' => $this->conflictMessage($request, $familyId, $dinerIds, $mealDate, $recipeId),
            'code' => 'health_warning',
            'errors' => ['recipe_id' => [$this->conflictMessage($request, $familyId, $dinerIds, $mealDate, $recipeId)]],
        ], 422));
    }

    /** A shared meal must not silently double-book a linked member's private plan. */
    private function assertNoPersonalDinerConflict(?int $familyId, array $dinerIds, string $plannedDate, string $mealType, ?int $ignorePlanId = null): void
    {
        if (! $familyId || ! $dinerIds) {
            return;
        }

        $userIds = HouseholdProfile::selectableForFamily($familyId)
            ->whereIn('id', $dinerIds)
            ->whereNotNull('user_id')
            ->pluck('user_id');
        if ($userIds->isEmpty()) {
            return;
        }

        $conflict = MealPlan::query()
            ->where('status', 'scheduled')
            ->whereNull('family_id')
            ->whereIn('user_id', $userIds)
            ->whereDate('planned_date', $plannedDate)
            ->where('meal_type', $mealType)
            ->when($ignorePlanId, fn ($query) => $query->whereKeyNot($ignorePlanId))
            ->exists();
        if ($conflict) {
            throw ValidationException::withMessages(['personal_conflicts' => ['A selected diner already has a personal meal in this date and meal slot. Change the household meal before saving.']]);
        }
    }

    /** Same rule as the batch endpoints: a draft belongs to its creator (and the household owner). */
    private function assertCanChangeDraft(Request $request, MealPlan $plan): void
    {
        if ($plan->status === 'draft') {
            abort_unless($plan->user_id === $request->user()->id || $this->isHouseholdOwner($request, $plan->family_id), 403);
        }
    }

    private function owns(Request $request, MealPlan $plan): void
    {
        if ($plan->family_id) {
            $this->canUseFamily($request, $plan->family_id);
        } else {
            abort_unless($plan->user_id === $request->user()->id, 403);
        }
    }

    private function visibleTo(Request $request)
    {
        $familyIds = FamilyMember::where('user_id', $request->user()->id)->where('status', 'accepted')->pluck('family_id');

        return MealPlan::where('status', '!=', 'draft')->where(fn ($query) => $query->where(fn ($personal) => $personal->where('user_id', $request->user()->id)->whereNull('family_id'))->orWhereIn('family_id', $familyIds));
    }

    /**
     * A personal plan consumes only its owner's personal pantry. A family plan
     * is intentionally checked only against its shared household pantry, so a
     * member's private groceries are never treated as household stock.
     */
    private function pantryForPlan(Request $request, MealPlan $mealPlan)
    {
        return $this->pantryQueryForPlan($request, $mealPlan)->get();
    }

    private function pantryQueryForPlan(Request $request, MealPlan $mealPlan)
    {
        return PantryItem::whereIn('freshness_status', ['fresh', 'review'])
            ->where(fn ($query) => $mealPlan->family_id
                ? $query->where('family_id', $mealPlan->family_id)
                : $query->where('user_id', $request->user()->id)->whereNull('family_id'));
    }

    /** Turn matcher data into the four UI states used on the meal-details page. */
    private function preflightIngredients(array $match)
    {
        return app(RecipeMatcher::class)->withStatus($match);
    }

    private function dinersForPlan(Request $request, MealPlan $mealPlan)
    {
        if (! $mealPlan->family_id) {
            return collect([[
                'id' => null,
                'name' => $request->user()->name,
                'relation' => 'Self',
            ]]);
        }

        return HouseholdProfile::selectableForFamily($mealPlan->family_id)
            ->whereIn('id', $mealPlan->diner_profile_ids ?? [])
            ->get(['id', 'name', 'relation'])
            ->values();
    }

    private function assertSavedMeal(MealPlan $mealPlan): void
    {
        abort_unless(in_array($mealPlan->status, ['scheduled', 'completed'], true), 422, 'Save this meal plan before viewing or cooking it.');
    }

    /** Create exactly one history row per completed meal plan. */
    private function recordMealHistory(Request $request, MealPlan $mealPlan, ?string $notes = null): void
    {
        MealHistory::firstOrCreate([
            'meal_plan_id' => $mealPlan->id,
        ], [
            'user_id' => $request->user()->id,
            'family_id' => $mealPlan->family_id,
            'recipe_id' => $mealPlan->recipe_id,
            'prepared_at' => now()->toDateString(),
            'servings' => $mealPlan->servings,
            'notes' => $notes,
        ]);
    }

    /** Says WHY a recipe was refused (the ingredient, or the low-sugar rule) instead of a generic "conflicts". */
    private function conflictMessage(Request $request, ?int $familyId, array $dinerIds, Carbon $mealDate, mixed $recipeId): string
    {
        $generic = 'This recipe conflicts with the active diner profile or dietary restrictions.';
        $recipe = \App\Services\RecipeCatalog::all()->firstWhere('id', $recipeId);
        if (! $recipe) {
            return $generic;
        }
        $profiles = $familyId ? HouseholdProfile::selectableForFamily($familyId)->whereIn('id', $dinerIds)->get() : collect([Profile::where('user_id', $request->user()->id)->first()]);
        $terms = $this->foodSafety->blockedTerms($profiles);
        $hit = $recipe->ingredients->pluck('name')->push($recipe->name)
            ->first(fn ($text) => $terms->contains(fn ($term) => $this->foodSafety->containsTerm((string) $text, $term)));
        if ($hit) {
            return "This recipe has {$hit}, which a diner here avoids (allergy or dietary restriction).";
        }
        if ($this->lowSugar()->hasLowSugarDiner($profiles) && ! $this->lowSugar()->allows($recipe, true)) {
            return 'This recipe has rice, noodles or other staple carbs (or sugar, or no protein and vegetables), so it does not fit a diabetic or low-sugar profile.';
        }

        return $generic;
    }

    private function safeRecipesFor(Request $request, ?int $familyId, array $dinerIds, ?Carbon $mealDate = null, bool $enforceLowSugar = true)
    {
        $profiles = $familyId ? HouseholdProfile::selectableForFamily($familyId)->whereIn('id', $dinerIds)->get() : collect([Profile::where('user_id', $request->user()->id)->first()]);
        $mealDate ??= now();
        $hasYoungChild = $profiles->filter()->contains(fn ($profile) => in_array(
            $this->childPlanner->ageBand($profile->birth_date ?? null, $mealDate),
            ['0-5_months', '6-11_months', '12-23_months', '2-5_years'],
            true,
        ));
        $lowSugarDiner = $this->lowSugar()->hasLowSugarDiner($profiles);
        return \App\Services\RecipeCatalog::all()
            ->filter(fn (Recipe $recipe) => $this->foodSafety->recipeIsSafe($recipe, $profiles))
            ->filter(fn (Recipe $recipe) => ! $hasYoungChild || ! $this->hasYoungChildConflict($recipe))
            ->filter(fn (Recipe $recipe) => ! $enforceLowSugar || $this->lowSugar()->allows($recipe, $lowSugarDiner))
            ->values();
    }






}
