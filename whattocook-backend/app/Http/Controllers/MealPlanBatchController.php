<?php

namespace App\Http\Controllers;

use App\Models\FamilyMember;
use App\Models\HouseholdProfile;
use App\Models\MealPlan;
use App\Models\MealPlanBatch;
use App\Models\PantryItem;
use App\Models\Profile;
use App\Models\Recipe;
use App\Models\ShoppingList;
use App\Services\PantryFreshnessService;
use App\Services\ChildMealPlanner;
use App\Services\RecipeMatcher;
use App\Services\DeterministicMealRanker;
use App\Services\FoodSafetyTaxonomy;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A generated plan is intentionally a draft first. The user reviews meals
 * and stock before this controller turns anything into a saved schedule.
 */
class MealPlanBatchController extends Controller
{
    use \App\Http\Controllers\Concerns\AuthorisesFamilyAccess;
    use \App\Http\Controllers\Concerns\PlansForHousehold;

    public function __construct(
        private readonly FoodSafetyTaxonomy $foodSafety,
        private readonly ChildMealPlanner $childPlanner,
    ) {}
    public function generate(Request $request, RecipeMatcher $matcher, ChildMealPlanner $childPlanner, DeterministicMealRanker $ranker, \App\Services\MealStructurePlanner $structure)
    {
        $data = $this->generationData($request);
        $familyId = $data['family_id'] ?? null;
        $start = Carbon::parse($data['start_date'])->startOfDay();
        $end = Carbon::parse($data['end_date'])->startOfDay();
        $batch = DB::transaction(function () use ($request, $data, $familyId, $start, $end, $childPlanner, $ranker, $structure) {
            $batch = MealPlanBatch::create([
                'user_id' => $request->user()->id,
                'family_id' => $familyId,
                'start_date' => $start->toDateString(),
                'end_date' => $end->toDateString(),
                'status' => 'draft',
                'generation_options' => collect($data)->only(['meal_types', 'diner_profile_ids', 'attendance_by_date', 'child_meal_modes', 'servings', 'cooking_time_budget', 'time_preference', 'leftover_strategy', 'dishes_per_meal'])->all(),
            ]);
            $chosen = [];
            $pantry = $this->pantryFor($request, $familyId);
            $history = MealPlan::where('status', 'scheduled')->where('user_id', $request->user()->id)->where('planned_date', '>=', now()->subDays(14))->get();
            // Loaded once: the catalog and the household roster do not change per day.
            $catalog = \App\Services\RecipeCatalog::all();
            $selectableProfiles = $familyId ? HouseholdProfile::selectableForFamily($familyId)->get()->keyBy('id') : collect();
            $ownProfile = $familyId ? null : $request->user()->profile()->firstOrCreate([]);
            $recentSides = []; // side dishes of the last few meals, so the plan rotates them
            for ($date = $start->copy(); $date->lte($end); $date->addDay()) {
                $dateKey = $date->toDateString();
                $dinerIds = $familyId ? ($data['attendance_by_date'][$dateKey] ?? $data['diner_profile_ids']) : [];
                $profiles = $familyId ? $selectableProfiles->only($dinerIds)->values() : collect();
                $childPlan = $familyId ? $childPlanner->plan($profiles, $date, $data['child_meal_modes'] ?? []) : null;
                $profilesForDay = $familyId ? $profiles : collect([$ownProfile]);
                $recipes = $ranker->rank($catalog, $profilesForDay, $pantry, $history, $data, $chosen, $date);
                // Low-sugar diners get protein + vegetable dishes only; other households keep every safe recipe.
                $lowSugarDay = $this->lowSugar()->hasLowSugarDiner($profilesForDay);
                $recipes = $recipes->filter(fn (Recipe $candidate) => $this->lowSugar()->allows($candidate, $lowSugarDay))->values();
                if ($recipes->isEmpty()) {
                    throw ValidationException::withMessages(['recipes' => ["No safe recipes are available for {$dateKey} and its selected diners."]]);
                }
                $shared = null;
                $usedToday = [];
                foreach ($data['meal_types'] as $mealIndex => $mealType) {
                    // Reuse one ulam across a day's requested meals; rice/side remains an editable serving choice.
                    $strategy = $data['leftover_strategy'] ?? 'avoid_leftovers';
                    $recipe = $strategy === 'reuse_ulam' && $shared
                        ? $shared
                        : ($strategy === 'avoid_leftovers'
                            ? ($recipes->first(fn (Recipe $candidate) => ! in_array($candidate->id, $usedToday, true)) ?? $recipes->first())
                            : $recipes->first());
                    // A meal with several dishes is built around an ulam or a soup, not a plain vegetable dish.
                    if ($structure->role($recipe) === 'vegetable') {
                        $peopleHere = $familyId ? (float) $childPlan['serving_equivalents'] : (float) $data['servings'];
                        $wantsMany = ($data['dishes_per_meal'] ?? 'auto') === 'auto' ? $structure->recommendedDishCount($peopleHere, $recipe) > 1 : (int) $data['dishes_per_meal'] > 1;
                        $anchor = $wantsMany ? $recipes->first(fn (Recipe $candidate) => $structure->role($candidate) !== 'vegetable' && ! in_array($candidate->id, $usedToday, true)) : null;
                        $recipe = $anchor ?? $recipe;
                    }
                    $shared ??= $recipe;
                    $usedToday[] = $recipe->id;
                    $chosen[] = $recipe->id;
                    $why = $recipe->why_chosen;
                    if ($mealIndex > 0 && ($data['leftover_strategy'] ?? '') === 'reuse_ulam') $why[] = 'Reuses today\'s ulam to reduce cooking and food waste; serve with rice or a side.';
                    if (($data['leftover_strategy'] ?? '') === 'main_with_rice_side') $why[] = 'Planned as a main dish; pair it with rice or a simple side.';
                    // How many dishes this meal gets: asked for, or worked out from the people eating and the main dish.
                    $equivalents = $familyId ? (float) $childPlan['serving_equivalents'] : (float) $data['servings'];
                    $requestedDishes = $data['dishes_per_meal'] ?? 'auto';
                    $dishCount = $requestedDishes === 'auto' ? $structure->recommendedDishCount($equivalents, $recipe) : (int) $requestedDishes;
                    if ($dishCount > 1) {
                        $why[] = 'Planned with '.$dishCount.' dishes so there is enough for everyone without cooking too much.';
                    }
                    $slot = [];
                    $slot[] = $mainPlan = MealPlan::create([
                        'user_id' => $request->user()->id,
                        'family_id' => $familyId,
                        'meal_plan_batch_id' => $batch->id,
                        'recipe_id' => $recipe->id,
                        'planned_date' => $dateKey,
                        'meal_type' => $mealType,
                        'status' => 'draft',
                        'servings' => $familyId ? max(1, (int) ceil($childPlan['serving_equivalents'])) : (int) $data['servings'],
                        'serving_equivalents' => $familyId ? $childPlan['serving_equivalents'] : (float) $data['servings'],
                        'diner_profile_ids' => $dinerIds ?: null,
                        'child_meal_plan' => $childPlan,
                        'selection_reason' => $why,
                        // With several dishes the extra dishes take the place of the automatic side dish.
                        'secondary_dish' => $side = ($familyId ? ($dishCount === 1 ? $this->secondaryDishFor($recipe, $recentSides) : false) : null),
                        'carb_choice' => 'white_rice',
                        'include_carb' => true,
                        'carb_side' => $familyId ? $this->lowSugar()->carbSide($profilesForDay) : null,
                        'estimated_carbs' => $recipe->carbs === null
                            ? 'Unavailable from current recipe nutrition data; selected carb side is not included.'
                            : 'Main dish estimate: about '.$recipe->carbs.' g per serving; selected carb side is not included.',
                        'diabetic_friendly_note' => $familyId ? $this->lowSugar()->diabeticFriendlyNote($profilesForDay) : null,
                    ]);
                    if (is_array($side)) {
                        $recentSides = array_slice([...$recentSides, $side['name']], -3);
                    }
                    $mainPlan->setRelation('recipe', $recipe);
                    // The extra dishes: the kinds the meal is missing (vegetables, soup, another ulam), safe for these diners.
                    foreach ($structure->wantedRoles($recipe, $dishCount) as $position => $wantedRole) {
                        $extra = $recipes->first(fn (Recipe $candidate) => $candidate->id !== $recipe->id && ! in_array($candidate->id, $usedToday, true) && $structure->role($candidate) === $wantedRole)
                            ?? $recipes->first(fn (Recipe $candidate) => $candidate->id !== $recipe->id && ! in_array($candidate->id, $usedToday, true));
                        if (! $extra) {
                            break;
                        }
                        $usedToday[] = $extra->id;
                        $chosen[] = $extra->id;
                        $slot[] = $extraPlan = MealPlan::create([
                            'user_id' => $request->user()->id,
                            'family_id' => $familyId,
                            'meal_plan_batch_id' => $batch->id,
                            'recipe_id' => $extra->id,
                            'planned_date' => $dateKey,
                            'meal_type' => $mealType,
                            'status' => 'draft',
                            'dish_order' => $position + 2,
                            'servings' => $mainPlan->servings,
                            'serving_equivalents' => $mainPlan->serving_equivalents,
                            'diner_profile_ids' => $dinerIds ?: null,
                            'child_meal_plan' => $childPlan,
                            'selection_reason' => array_merge($extra->why_chosen, ['Added as the '.($wantedRole === 'ulam' ? 'second ulam' : ($wantedRole === 'soup' ? 'soup (sabaw)' : 'vegetable dish')).' to balance the meal.']),
                            // Rice and the automatic side belong to the main dish only.
                            'secondary_dish' => $familyId ? false : null,
                            'carb_choice' => 'white_rice',
                            'include_carb' => false,
                            'carb_side' => null,
                            'estimated_carbs' => $extra->carbs === null ? null : 'Dish estimate: about '.$extra->carbs.' g per serving.',
                            'diabetic_friendly_note' => $familyId ? $this->lowSugar()->diabeticFriendlyNote($profilesForDay) : null,
                        ]);
                        $extraPlan->setRelation('recipe', $extra);
                    }
                    $structure->rebalance(collect($slot));
                }
            }

            return $batch;
        });

        return response()->json($this->present($request, $batch, $matcher), 201);
    }

    public function show(Request $request, MealPlanBatch $mealPlanBatch, RecipeMatcher $matcher)
    {
        $this->authorise($request, $mealPlanBatch);

        return response()->json($this->present($request, $mealPlanBatch, $matcher));
    }

    public function updateMeal(Request $request, MealPlanBatch $mealPlanBatch, MealPlan $mealPlan, RecipeMatcher $matcher, ChildMealPlanner $childPlanner)
    {
        $this->authoriseDraft($request, $mealPlanBatch);
        if ($request->exists('recipe_id')) {
            $recipeId = filter_var($request->input('recipe_id'), FILTER_VALIDATE_INT);
            if ($recipeId === false) {
                throw ValidationException::withMessages(['recipe_id' => ['The recipe id field must be an integer.']]);
            }
            $request->merge(['recipe_id' => (int) $recipeId]);
        }
        abort_unless($mealPlan->meal_plan_batch_id === $mealPlanBatch->id && $mealPlan->status === 'draft', 404);
        $data = $request->validate([
            'recipe_id' => 'sometimes|integer|exists:recipes,id',
            'planned_date' => 'sometimes|date|after_or_equal:'.$mealPlanBatch->start_date->toDateString().'|before_or_equal:'.$mealPlanBatch->end_date->toDateString(),
            'meal_type' => 'sometimes|string|in:breakfast,lunch,dinner',
            'servings' => 'sometimes|integer|min:1|max:100',
            'carb_choice' => 'sometimes|string|in:white_rice,brown_rice,quinoa,sweet_potato,potato,corn',
            'include_carb' => 'sometimes|boolean',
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
            'diner_profile_ids' => 'sometimes|nullable|array',
            'diner_profile_ids.*' => 'integer|distinct',
            'child_meal_modes' => 'sometimes|array',
            'child_meal_modes.*' => 'in:family_meal_with_adaptation,separate_child_meal,exclude',
        ]);
        $familyId = $mealPlanBatch->family_id;
        $diners = array_key_exists('diner_profile_ids', $data)
            ? $this->validatedDiners($familyId, $data['diner_profile_ids'] ?? [])
            : ($mealPlan->diner_profile_ids ?? []);
        if ($familyId && ! $diners) {
            throw ValidationException::withMessages(['diner_profile_ids' => ['Choose at least one household diner.']]);
        }
        if ($familyId) {
            $profiles = HouseholdProfile::selectableForFamily($familyId)->whereIn('id', $diners)->get();
            $choice = $data['carb_choice'] ?? $mealPlan->carb_choice ?? 'white_rice';
            $freshSide = $this->lowSugar()->carbSide($profiles, $choice);
            $existingInclusion = collect($mealPlan->carb_side['per_member'] ?? [])->keyBy('member_profile_id');
            foreach ($freshSide['per_member'] as &$memberOption) {
                if (isset($existingInclusion[$memberOption['member_profile_id']]['included'])) {
                    $memberOption['included'] = $existingInclusion[$memberOption['member_profile_id']]['included'];
                }
                if (array_key_exists('include_carb', $data)) {
                    $memberOption['included'] = (bool) $data['include_carb'];
                }
            }
            unset($memberOption);
            if (array_key_exists('carb_side', $data)) {
                $requestedOptions = collect($data['carb_side']['per_member'])->keyBy('member_profile_id');
                if ($requestedOptions->keys()->diff($diners)->isNotEmpty()) {
                    throw ValidationException::withMessages(['carb_side' => ['Carb choices must belong to the selected diners.']]);
                }
                foreach ($freshSide['per_member'] as &$memberOption) {
                    if (isset($requestedOptions[$memberOption['member_profile_id']]['included'])) {
                        $memberOption['included'] = $requestedOptions[$memberOption['member_profile_id']]['included'];
                    }
                }
                unset($memberOption);
            }
            $data['carb_side'] = $freshSide;
            $data['diabetic_friendly_note'] = $this->lowSugar()->hasLowSugarDiner($profiles)
                ? 'Meals are filtered to avoid obvious sugary ingredients. Carb suggestions are general options, not medical advice; follow your care team’s guidance.'
                : null;
        }
        $recipeId = $data['recipe_id'] ?? $mealPlan->recipe_id;
        // One lookup in the cached catalogue (ingredients already loaded) instead of two queries.
        $selectedRecipe = \App\Services\RecipeCatalog::all()->firstWhere('id', $recipeId);
        if ($familyId) {
            // Only a meal with ONE dish gets the automatic side dish; with several dishes the extra dishes take its place.
            $data['secondary_dish'] = (int) $mealPlan->dish_order === 1 && ! $this->draftSlotHasOthers($mealPlanBatch, $mealPlan, $data) ? $this->secondaryDishFor($selectedRecipe) : false;
        }
        if (array_key_exists('recipe_id', $data) || ! $mealPlan->estimated_carbs) {
            $data['estimated_carbs'] = $selectedRecipe?->carbs === null
                ? 'Unavailable from current recipe nutrition data; selected carb side is not included.'
                : 'Main dish estimate: about '.$selectedRecipe->carbs.' g per serving; selected carb side is not included.';
        }
        if (! $this->rankedSafeRecipes($request, $familyId, $diners, Carbon::parse($data['planned_date'] ?? $mealPlan->planned_date))->contains('id', $recipeId)) {
            throw ValidationException::withMessages(['recipe_id' => ['This recipe conflicts with the diners or dietary restrictions for this meal.']]);
        }
        $childPlan = null;
        if ($familyId) {
            $planDate = Carbon::parse($data['planned_date'] ?? $mealPlan->planned_date);
            $profiles = HouseholdProfile::selectableForFamily($familyId)->whereIn('id', $diners)->get();
            $childPlan = $childPlanner->plan($profiles, $planDate, $mealPlanBatch->generation_options['child_meal_modes'] ?? []);
        }
        $maxDishes = (int) config('meal_portions.max_dishes', 4);
        $targetDate = Carbon::parse($data['planned_date'] ?? $mealPlan->planned_date)->toDateString();
        $targetType = $data['meal_type'] ?? $mealPlan->meal_type;
        if (($targetDate !== $mealPlan->planned_date->toDateString() || $targetType !== $mealPlan->meal_type)
            && $mealPlanBatch->mealPlans()->where('status', 'draft')->whereDate('planned_date', $targetDate)->where('meal_type', $targetType)->where('id', '!=', $mealPlan->id)->count() >= $maxDishes) {
            throw ValidationException::withMessages(['meal_type' => ["That meal already has {$maxDishes} dishes. Remove one first."]]);
        }
        $mealPlan->update($data + [
            'diner_profile_ids' => $diners ?: null,
            'child_meal_plan' => $childPlan,
            'serving_equivalents' => $childPlan['serving_equivalents'] ?? ($data['servings'] ?? $mealPlan->servings),
        ]);
        $this->rebalanceDrafts($mealPlanBatch);

        return response()->json($this->present($request, $mealPlanBatch->fresh(), $matcher));
    }

    /** True when another draft dish is in the same meal (date + meal type) of this batch. */
    private function draftSlotHasOthers(MealPlanBatch $batch, MealPlan $plan, array $data = []): bool
    {
        return $batch->mealPlans()->where('status', 'draft')
            ->whereDate('planned_date', Carbon::parse($data['planned_date'] ?? $plan->planned_date)->toDateString())
            ->where('meal_type', $data['meal_type'] ?? $plan->meal_type)
            ->where('id', '!=', $plan->id)->exists();
    }

    /**
     * After a draft dish changes: number each meal's dishes 1..n, keep rice and the automatic side with a single main
     * dish only, and give each dish its share of the meal.
     */
    private function rebalanceDrafts(MealPlanBatch $batch): void
    {
        $groups = $batch->mealPlans()->with('recipe.ingredients')->where('status', 'draft')->get()
            ->groupBy(fn (MealPlan $plan) => $plan->planned_date->toDateString().'|'.$plan->meal_type);
        foreach ($groups as $group) {
            $dishes = $group->sortBy([['dish_order', 'asc'], ['id', 'asc']])->values();
            foreach ($dishes as $index => $plan) {
                $changes = [];
                if ((int) $plan->dish_order !== $index + 1) {
                    $changes['dish_order'] = $index + 1;
                }
                if ($dishes->count() > 1) {
                    if ($index > 0 && ($plan->include_carb || $plan->carb_side !== null)) {
                        $changes += ['include_carb' => false, 'carb_side' => null];
                    }
                    if ($plan->secondary_dish !== null && $plan->family_id) {
                        $changes['secondary_dish'] = false;
                    }
                }
                if ($changes) {
                    $plan->forceFill($changes)->save();
                }
            }
            app(\App\Services\MealStructurePlanner::class)->rebalance($dishes);
        }
    }

    public function addShortagesToShoppingList(Request $request, MealPlanBatch $mealPlanBatch, RecipeMatcher $matcher, \App\Services\ShoppingListAggregationService $shopping)
    {
        $this->authorise($request, $mealPlanBatch);
        $summary = $this->summary($request, $mealPlanBatch, $matcher);
        $items = collect($summary['shortages'])->map(function (array $shortage) use ($request, $mealPlanBatch, $shopping) {
            return $shopping->add($request->user()->id, $mealPlanBatch->family_id, $shortage['name'], $shortage['missing_quantity'], $shortage['unit'] ?? null);
        })->values();

        return response()->json(['items' => $items, 'message' => 'Plan shortages were added to the shopping list.'], 201);
    }

    /** Add newly purchased ingredients as real, freshness-tracked pantry lots. */
    public function addPurchasedItems(Request $request, MealPlanBatch $mealPlanBatch, PantryFreshnessService $freshness, RecipeMatcher $matcher, \App\Services\PantryUnitService $units)
    {
        $this->authoriseDraft($request, $mealPlanBatch);
        $data = $request->validate([
            'items' => 'required|array|min:1|max:100',
            'items.*.name' => 'required|string|max:255',
            'items.*.quantity' => 'required|numeric|gt:0|max:999999999.999',
            'items.*.unit' => 'required|string|max:50',
            'items.*.purchase_date' => 'nullable|date',
            'items.*.expiry_date' => 'nullable|date|after_or_equal:items.*.purchase_date',
            'items.*.storage_type' => 'nullable|in:room_temperature,refrigerated,frozen,other,unknown',
        ]);
        $items = DB::transaction(function () use ($data, $request, $mealPlanBatch, $freshness, $units) {
            return collect($data['items'])->map(function (array $item) use ($request, $mealPlanBatch, $freshness, $units) {
                $item['unit'] = $units->requireSupportedForPantry($item['unit']);
                $source = 'unknown';
                $storageType = $item['storage_type'] ?? 'unknown';
                $estimate = $freshness->estimate($item['name'], $item['unit'], $storageType, $source);
                // Optional validated fields are omitted from Laravel's validated data.
                // Read them defensively so purchases without a printed expiry date work.
                $expiryDate = $item['expiry_date'] ?? null;

                return PantryItem::create([
                    'user_id' => $request->user()->id,
                    // A batch always defines the pantry scope: null is personal;
                    // a family ID is the household's shared pantry.
                    'family_id' => $mealPlanBatch->family_id,
                    'name' => $item['name'],
                    'quantity' => (string) $item['quantity'],
                    'quantity_value' => $item['quantity'],
                    'unit' => $item['unit'],
                    'purchase_date' => $item['purchase_date'] ?? now()->toDateString(),
                    'purchase_source' => $source,
                    'storage_type' => $storageType,
                    'freshness_condition' => 'unknown',
                    'expiry_date' => $expiryDate ?? $estimate['expiry_date'],
                    'freshness_review_date' => $expiryDate ?? $estimate['review_date'],
                    'freshness_status' => $expiryDate ? 'fresh' : $estimate['status'],
                    'freshness_confidence' => $expiryDate ? 'high' : $estimate['confidence'],
                    'is_expiry_estimated' => $expiryDate === null,
                ]);
            })->values();
        });

        return response()->json(['items' => $items, 'preview' => $this->present($request, $mealPlanBatch->fresh(), $matcher)], 201);
    }

    public function save(Request $request, MealPlanBatch $mealPlanBatch, RecipeMatcher $matcher)
    {
        $this->authoriseDraft($request, $mealPlanBatch);
        $data = $request->validate([
            'conflict_action' => 'nullable|in:keep_existing,replace_conflicting',
            'add_shortages_to_shopping_list' => 'nullable|boolean',
        ]);
        $drafts = $mealPlanBatch->mealPlans()->with('recipe.ingredients')->where('status', 'draft')->get();
        abort_if($drafts->isEmpty(), 422, 'This draft has no meals to save.');
        // Re-check safety once per diner set and meal date (child age bands depend on the meal's
        // own date, exactly as generate and updateMeal do), not once per draft against today.
        $safeRecipeIds = [];
        foreach ($drafts as $draft) {
            $diners = collect($draft->diner_profile_ids ?? [])->sort()->values()->all();
            $date = $draft->planned_date->toDateString();
            $key = implode(',', $diners).'|'.$date;
            $safeRecipeIds[$key] ??= $this->rankedSafeRecipes($request, $mealPlanBatch->family_id, $diners, Carbon::parse($date))->pluck('id')->all();
            if (! in_array($draft->recipe_id, $safeRecipeIds[$key], true)) {
                throw ValidationException::withMessages(['recipe_id' => ["{$draft->recipe->name} is no longer safe for its selected diners."]]);
            }
        }
        $summary = $this->summary($request, $mealPlanBatch, $matcher);

        DB::transaction(function () use ($request, $mealPlanBatch, $drafts, $data, $summary) {
            // Atomic claim: only one request can move this batch out of 'draft'. A second,
            // simultaneous save (double tap) gets a 422 instead of adding shortages twice.
            $claimed = MealPlanBatch::whereKey($mealPlanBatch->id)->where('status', 'draft')->update(['status' => 'saved', 'saved_at' => now()]);
            abort_if($claimed === 0, 422, 'This plan is no longer a draft.');
            $personalConflicts = $this->personalDinerConflictsFor($mealPlanBatch, $drafts);
            if ($personalConflicts->isNotEmpty()) {
                throw ValidationException::withMessages(['personal_conflicts' => ['A selected diner already has a personal meal in one or more of these slots. Change the household draft before saving.']]);
            }
            $conflicts = $this->conflictsFor($request, $mealPlanBatch, $drafts);
            if ($conflicts->isNotEmpty()) {
                if (($data['conflict_action'] ?? 'keep_existing') !== 'replace_conflicting') {
                    throw ValidationException::withMessages(['conflicts' => ['Some slots are already scheduled. Choose which existing meals to replace before saving.']]);
                }
                if ($conflicts->contains(fn (MealPlan $plan) => $plan->completed_at !== null)) {
                    throw ValidationException::withMessages(['conflicts' => ['A completed meal cannot be replaced.']]);
                }
                $conflicts->each->delete();
            }
            if ($data['add_shortages_to_shopping_list'] ?? false) {
                foreach ($summary['shortages'] as $shortage) {
                    app(\App\Services\ShoppingListAggregationService::class)->add(
                        $request->user()->id, $mealPlanBatch->family_id, $shortage['name'], $shortage['missing_quantity'], $shortage['unit'] ?? null,
                    );
                }
            }
            $mealPlanBatch->mealPlans()->where('status', 'draft')->update(['status' => 'scheduled']);
            foreach ($mealPlanBatch->mealPlans()->get()->unique(fn (MealPlan $plan) => $plan->planned_date->toDateString().'|'.$plan->meal_type) as $plan) {
                app(\App\Services\MealStructurePlanner::class)->rebalanceSlot($plan->user_id, $plan->family_id, $plan->planned_date->toDateString(), $plan->meal_type);
            }
        });

        return response()->json(['batch' => $mealPlanBatch->fresh(), 'meal_plans' => $mealPlanBatch->mealPlans()->with('recipe.ingredients')->get(), 'summary' => $summary, 'disclaimer' => 'Consult a doctor or dietitian for specific dietary needs.', 'message' => 'Meal plan saved.']);
    }

    public function discard(Request $request, MealPlanBatch $mealPlanBatch)
    {
        $this->authoriseDraft($request, $mealPlanBatch);
        DB::transaction(function () use ($mealPlanBatch) {
            $mealPlanBatch->mealPlans()->where('status', 'draft')->delete();
            $mealPlanBatch->update(['status' => 'discarded', 'discarded_at' => now()]);
        });

        return response()->noContent();
    }

    private function present(Request $request, MealPlanBatch $batch, RecipeMatcher $matcher): array
    {
        $batch->load(['mealPlans' => fn ($query) => $query->with('recipe.ingredients')->orderBy('planned_date')->orderBy('meal_type')]);

        return [
            'batch' => $batch,
            'meal_plans' => $batch->mealPlans,
            'disclaimer' => 'Consult a doctor or dietitian for specific dietary needs.',
            'summary' => $this->summary($request, $batch, $matcher),
            'conflicts' => $this->conflictsFor($request, $batch, $batch->mealPlans)->values(),
            // Never expose a household member's personal recipe. The UI only
            // needs to know which selected diner and time slot must be changed.
            'personal_conflicts' => $this->personalDinerConflictsFor($batch, $batch->mealPlans)->values(),
        ];
    }

    private function summary(Request $request, MealPlanBatch $batch, RecipeMatcher $matcher): array
    {
        $plans = $batch->mealPlans()->with('recipe.ingredients')->where('status', 'draft')->orderBy('planned_date')->orderBy('meal_type')->get();
        $pantry = $this->pantryFor($request, $batch->family_id);
        $requirements = [];
        $termsByDiners = []; // one profile lookup per distinct set of diners, not one per meal
        foreach ($plans as $plan) {
            $diners = $plan->diner_profile_ids ?? [];
            sort($diners);
            $terms = $termsByDiners[implode(',', $diners)] ??= $this->swapBlockedTerms($request, $batch->family_id, $diners);
            // Substitutes come from one match per plan (it was recomputed for every ingredient), filtered for this meal's diners.
            $planMissing = collect($matcher->match($plan->recipe, $pantry, $this->servingEquivalent($plan), $terms)['missing_ingredients']);
            foreach ($plan->recipe->ingredients as $ingredient) {
                $quantity = $this->quantity($ingredient->quantity);
                $scale = $this->servingEquivalent($plan) / max(1, (int) ($plan->recipe->servings ?: 1));
                $required = $quantity === null ? null : $quantity * $scale;
                $normalised = $this->normaliseRequirement($ingredient->name, $ingredient->unit, $required);
                $key = $normalised['key'];
                $requirements[$key] ??= ['name' => $ingredient->name, 'unit' => $normalised['unit'], 'required_quantity' => 0.0, 'needs_review' => false, 'substitutes' => []];
                if ($required === null) {
                    $requirements[$key]['needs_review'] = true;
                } else {
                    $requirements[$key]['required_quantity'] += $normalised['quantity'];
                }
                $match = $planMissing->firstWhere('name', $ingredient->name);
                if ($match) {
                    $requirements[$key]['substitutes'] = $match['substitutes'] ?? [];
                }
            }
            foreach ($plan->secondary_dish['ingredients'] ?? [] as $ingredient) {
                $quantity = $this->quantity($ingredient['quantity'] ?? null);
                $scale = $this->servingEquivalent($plan) / max(1, (int) ($plan->recipe->servings ?: 1));
                $required = $quantity === null ? null : $quantity * $scale;
                $normalised = $this->normaliseRequirement($ingredient['name'], $ingredient['unit'] ?? null, $required);
                $key = $normalised['key'];
                $requirements[$key] ??= ['name' => $ingredient['name'], 'unit' => $normalised['unit'], 'required_quantity' => 0.0, 'needs_review' => false, 'substitutes' => []];
                if ($required === null) {
                    $requirements[$key]['needs_review'] = true;
                } else {
                    $requirements[$key]['required_quantity'] += $normalised['quantity'];
                }
            }
            if ($plan->include_carb) {
                $allMembers = collect($plan->carb_side['per_member'] ?? []);
                $members = $allMembers->filter(fn ($item) => $item['included'] ?? true);
                if ($members->isNotEmpty()) {
                    foreach ($members as $member) {
                        $carb = ($member['diabetic_friendly'] ?? false)
                            ? ['name' => 'brown rice', 'quantity' => 0.5, 'unit' => 'cup']
                            : ['name' => 'white rice', 'quantity' => 1, 'unit' => 'cup'];
                        $normalised = $this->normaliseRequirement($carb['name'], $carb['unit'], $carb['quantity'] * $this->peopleEquivalent($plan) / max(1, $allMembers->count()));
                        $key = $normalised['key'];
                        $requirements[$key] ??= ['name' => $carb['name'], 'unit' => $normalised['unit'], 'required_quantity' => 0.0, 'needs_review' => false, 'substitutes' => []];
                        $requirements[$key]['required_quantity'] += $normalised['quantity'];
                    }
                }
                // Plans without a chosen family carb side (e.g. personal plans) add no carb to shortages.
            }
        }
        $items = collect($requirements)->map(function (array $requirement) use ($matcher, $pantry) {
            $availability = $matcher->availabilityFor($requirement['name'], $requirement['unit'], $pantry);
            // Staples ("always have") are never a shortage or a review item.
            $staple = $availability['is_staple'];
            $missing = $staple ? 0 : ($requirement['needs_review'] ? null : max(0, round($requirement['required_quantity'] - $availability['quantity'], 3)));
            return $requirement + [
                'required_quantity' => $requirement['needs_review'] ? null : round($requirement['required_quantity'], 3),
                'pantry_quantity' => $availability['has_stock'] ? round($availability['quantity'], 3) : null,
                'missing_quantity' => $missing,
                'is_staple' => $staple,
                'status' => $staple ? 'ready' : ($requirement['needs_review'] ? 'needs_review' : ($missing > 0 ? ($availability['has_stock'] ? 'low_stock' : 'missing') : 'ready')),
            ];
        })->values();

        return [
            'meal_count' => $plans->count(),
            'ready_count' => $items->where('status', 'ready')->count(),
            'ingredients' => $items,
            'shortages' => $items->whereIn('status', ['low_stock', 'missing'])->values(),
            'needs_review' => $items->where('status', 'needs_review')->values(),
        ];
    }







    private function generationData(Request $request): array
    {
        $data = $request->validate([
            'family_id' => 'nullable|integer|exists:families,id', 'start_date' => 'required|date', 'end_date' => 'required|date|after_or_equal:start_date',
            'meal_types' => 'required|array|min:1', 'meal_types.*' => 'string|in:breakfast,lunch,dinner',
            'diner_profile_ids' => 'sometimes|array', 'diner_profile_ids.*' => 'integer|distinct',
            // The client already prevents duplicate selections, but a stale UI must
            // not turn a harmless duplicate diner ID into a raw validation error.
            // validatedDiners() below canonicalizes each date's list safely.
            'attendance_by_date' => 'sometimes|array', 'attendance_by_date.*' => 'array', 'attendance_by_date.*.*' => 'integer',
            'child_meal_modes' => 'sometimes|array', 'child_meal_modes.*' => 'in:family_meal_with_adaptation,separate_child_meal,exclude',
            'servings' => 'nullable|integer|min:1|max:100',
            'cooking_time_budget' => 'nullable|string|in:15,30,45,60,90+',
            'time_preference' => 'nullable|string|in:strict,flexible',
            'leftover_strategy' => 'nullable|string|in:avoid_leftovers,reuse_ulam,main_with_rice_side',
            // How many dishes each meal gets: "auto" decides from the number of people and whether the main dish is a one-pot meal.
            'dishes_per_meal' => 'nullable|in:auto,1,2,3,4',
        ]);
        $familyId = $data['family_id'] ?? null;
        $this->canUseFamily($request, $familyId);
        $data['diner_profile_ids'] = $this->validatedDiners($familyId, $data['diner_profile_ids'] ?? []);
        if ($familyId && ! $data['diner_profile_ids']) {
            throw ValidationException::withMessages(['diner_profile_ids' => ['Choose at least one household diner.']]);
        }
        foreach (array_keys($data['attendance_by_date'] ?? []) as $date) {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $date);
            if ($parsed === false || $parsed->format('Y-m-d') !== (string) $date) {
                throw ValidationException::withMessages(['attendance_by_date' => ['Attendance dates must be written as YYYY-MM-DD.']]);
            }
        }
        foreach ($data['attendance_by_date'] ?? [] as $date => $dinerIds) {
            if (! Carbon::parse($date)->betweenIncluded(Carbon::parse($data['start_date']), Carbon::parse($data['end_date']))) {
                throw ValidationException::withMessages(['attendance_by_date' => ['Attendance dates must be inside the plan range.']]);
            }
            $data['attendance_by_date'][$date] = $this->validatedDiners($familyId, $dinerIds);
        }
        if (Carbon::parse($data['start_date'])->diffInDays(Carbon::parse($data['end_date'])) > 55) {
            throw ValidationException::withMessages(['end_date' => ['A draft plan can cover up to 56 days (8 weeks).']]);
        }
        $data['servings'] ??= max(1, count($data['diner_profile_ids']));
        $data['cooking_time_budget'] ??= '60';
        $data['time_preference'] ??= 'flexible';
        $data['leftover_strategy'] ??= 'avoid_leftovers';

        return $data;
    }

    private function conflictsFor(Request $request, MealPlanBatch $batch, $drafts)
    {
        $keys = collect($drafts)->map(fn (MealPlan $plan) => $plan->planned_date->toDateString().'|'.$plan->meal_type)->all();
        return MealPlan::query()->where('status', 'scheduled')
            ->where('family_id', $batch->family_id)
            ->when($batch->family_id === null, fn ($query) => $query->where('user_id', $request->user()->id))
            ->whereBetween('planned_date', [$batch->start_date, $batch->end_date])
            ->get()->filter(fn (MealPlan $plan) => in_array($plan->planned_date->toDateString().'|'.$plan->meal_type, $keys, true))->values();
    }

    /** Personal schedules remain private, but prevent double-booking a selected linked diner. */
    private function personalDinerConflictsFor(MealPlanBatch $batch, $drafts)
    {
        if (! $batch->family_id) {
            return collect();
        }

        $drafts = collect($drafts)->filter(fn (MealPlan $plan) => $plan->status === 'draft')->values();
        $profileIds = $drafts->flatMap(fn (MealPlan $plan) => $plan->diner_profile_ids ?? [])->unique()->values();
        if ($drafts->isEmpty() || $profileIds->isEmpty()) {
            return collect();
        }

        $profiles = HouseholdProfile::selectableForFamily($batch->family_id)
            ->whereIn('id', $profileIds)
            ->whereNotNull('user_id')
            ->get(['id', 'user_id', 'name'])
            ->keyBy('id');
        if ($profiles->isEmpty()) {
            return collect();
        }

        $slotProfiles = [];
        foreach ($drafts as $draft) {
            foreach ($draft->diner_profile_ids ?? [] as $profileId) {
                $profile = $profiles->get($profileId);
                if ($profile) {
                    $slotProfiles[$profile->user_id.'|'.$draft->planned_date->toDateString().'|'.$draft->meal_type] = $profile;
                }
            }
        }

        return MealPlan::query()
            ->where('status', 'scheduled')
            ->whereNull('family_id')
            ->whereIn('user_id', $profiles->pluck('user_id')->unique())
            ->whereBetween('planned_date', [$batch->start_date, $batch->end_date])
            ->get(['user_id', 'planned_date', 'meal_type'])
            ->map(function (MealPlan $plan) use ($slotProfiles) {
                $key = $plan->user_id.'|'.$plan->planned_date->toDateString().'|'.$plan->meal_type;
                $profile = $slotProfiles[$key] ?? null;
                if (! $profile) {
                    return null;
                }

                return [
                    'diner_profile_id' => $profile->id,
                    'diner_name' => $profile->name,
                    'planned_date' => $plan->planned_date->toDateString(),
                    'meal_type' => $plan->meal_type,
                ];
            })
            ->filter()
            ->unique(fn (array $conflict) => $conflict['diner_profile_id'].'|'.$conflict['planned_date'].'|'.$conflict['meal_type'])
            ->values();
    }

    private function rankedSafeRecipes(Request $request, ?int $familyId, array $dinerIds, ?Carbon $mealDate = null)
    {
        $profiles = $familyId
            ? HouseholdProfile::selectableForFamily($familyId)->whereIn('id', $dinerIds)->get()
            : collect([$request->user()->profile()->firstOrCreate([])]);
        $likes = $profiles->flatMap(fn ($profile) => $profile->likes ?? [])->map(fn ($value) => strtolower($value))->filter()->unique();
        $dislikes = $profiles->flatMap(fn ($profile) => $profile->dislikes ?? [])->map(fn ($value) => strtolower($value))->filter()->unique();
        $pantryNames = $this->pantryFor($request, $familyId)->pluck('name')->map(fn ($value) => strtolower($value));

        $mealDate ??= now();
        // Child safety rules apply only to household diners; a personal plan has no child profiles.
        $hasYoungChild = $familyId !== null && $profiles->contains(fn ($profile) => in_array(
            $this->childPlanner->ageBand($profile->birth_date, $mealDate),
            ['0-5_months', '6-11_months', '12-23_months', '2-5_years'],
            true,
        ));
        $lowSugarDiner = $this->lowSugar()->hasLowSugarDiner($profiles);

        return \App\Services\RecipeCatalog::all()
            ->filter(fn (Recipe $recipe) => $this->foodSafety->recipeIsSafe($recipe, $profiles))
            ->filter(fn (Recipe $recipe) => ! $hasYoungChild || ! $this->hasYoungChildConflict($recipe))
            ->filter(fn (Recipe $recipe) => $this->lowSugar()->allows($recipe, $lowSugarDiner))
            ->map(function (Recipe $recipe) use ($likes, $dislikes, $pantryNames) {
            $terms = $recipe->ingredients->pluck('name')->push($recipe->name)->map(fn ($value) => strtolower($value));
            $hits = $recipe->ingredients->filter(fn ($ingredient) => $pantryNames->contains(fn ($item) => str_contains($item, strtolower($ingredient->name)) || str_contains(strtolower($ingredient->name), $item)))->count();
            $score = $recipe->ingredients->isEmpty() ? 0 : ($hits / $recipe->ingredients->count()) * 40;
            $score += $likes->filter(fn ($like) => $terms->contains(fn ($term) => str_contains($term, $like)))->count() * 25;
            $score -= $dislikes->filter(fn ($dislike) => $terms->contains(fn ($term) => str_contains($term, $dislike)))->count() * 20;
            $recipe->generation_score = $score;
            return $recipe;
        })->sortByDesc('generation_score')->values();
    }

    private function authorise(Request $request, MealPlanBatch $batch): void
    {
        if ($batch->family_id) {
            $this->canUseFamily($request, $batch->family_id);
        } else {
            abort_unless($batch->user_id === $request->user()->id, 403);
        }
        if ($batch->status === 'draft') {
            $isHouseholdOwner = $batch->family_id && FamilyMember::where([
                'family_id' => $batch->family_id,
                'user_id' => $request->user()->id,
                'status' => 'accepted',
                'role' => 'owner',
            ])->exists();
            abort_unless($batch->user_id === $request->user()->id || $isHouseholdOwner, 403);
        }
    }

    private function authoriseDraft(Request $request, MealPlanBatch $batch): void
    {
        $this->authorise($request, $batch);
        abort_unless($batch->status === 'draft', 422, 'This plan is no longer a draft.');
    }

    private function quantity($value): ?float
    {
        if ($value === null || $value === '') return null;
        if (is_numeric($value)) return (float) $value;
        $value = trim((string) $value);
        if (preg_match('/^(\d+(?:\.\d+)?)\s*\/\s*(\d+(?:\.\d+)?)$/', $value, $match)) {
            return (float) $match[1] / (float) $match[2];
        }
        if (preg_match('/^(\d+(?:\.\d+)?)\s+(\d+)\s*\/\s*(\d+)$/', $value, $match)) {
            return (float) $match[1] + ((float) $match[2] / (float) $match[3]);
        }

        return preg_match('/\d+(?:\.\d+)?/', $value, $match) ? (float) $match[0] : null;
    }

    /** Aggregate equivalent mass/volume units before comparing the full draft to pantry stock. */
    private function normaliseRequirement(string $name, ?string $unit, ?float $quantity): array
    {
        $normalisedUnit = strtolower(trim($unit ?? ''));
        $factor = match ($normalisedUnit) {
            'kg', 'kilogram', 'kilograms', 'l', 'litre', 'litres', 'liter', 'liters' => 1000.0,
            default => 1.0,
        };
        $canonicalUnit = match ($normalisedUnit) {
            'kg', 'kilogram', 'kilograms', 'g', 'gram', 'grams' => 'g',
            'l', 'litre', 'litres', 'liter', 'liters', 'ml', 'millilitre', 'millilitres', 'milliliter', 'milliliters' => 'ml',
            default => $unit,
        };

        return [
            'key' => strtolower(trim($name)).'|'.strtolower(trim($canonicalUnit ?? '')),
            'unit' => $canonicalUnit,
            'quantity' => $quantity === null ? null : $quantity * $factor,
        ];
    }
}
