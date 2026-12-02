<?php

namespace App\Http\Controllers\Concerns;

use App\Models\HouseholdProfile;
use App\Models\MealPlan;
use App\Models\PantryItem;
use App\Models\Recipe;
use App\Services\LowSugarMealPolicy;
use App\Services\SecondaryDishPlanner;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Helpers shared by every controller that plans meals for a personal or
 * family scope (recipes, meal plans, meal-plan batches).
 * See docs/13-meal-planning-lifecycle.md.
 */
trait PlansForHousehold
{
    protected function lowSugar(): LowSugarMealPolicy
    {
        return app(LowSugarMealPolicy::class);
    }

    protected function secondaryDishFor(?Recipe $main, array $avoidNames = []): array
    {
        return app(SecondaryDishPlanner::class)->forRecipe($main, $avoidNames);
    }

    /** De-duplicates diner ids and rejects any that are not selectable in the family. */
    protected function validatedDiners(?int $familyId, array $dinerIds): array
    {
        $dinerIds = array_values(array_unique(array_map('intval', $dinerIds)));
        if (! $dinerIds) {
            return [];
        }
        if (! $familyId || HouseholdProfile::selectableForFamily($familyId)->whereIn('id', $dinerIds)->count() !== count($dinerIds)) {
            throw ValidationException::withMessages(['diner_profile_ids' => ['Each diner must belong to the selected household.']]);
        }

        return $dinerIds;
    }

    /**
     * Allergy and diet terms of everyone who will eat (the named diners, or the whole household when none are named;
     * the person themself for a personal plan). Used so a suggested swap is never something a diner avoids.
     * This is a hard safety rule, so household privacy settings do not hide a profile from it.
     *
     * @param  array<int, int>|null  $dinerIds
     */
    protected function swapBlockedTerms(Request $request, ?int $familyId, ?array $dinerIds = null): \Illuminate\Support\Collection
    {
        return app(\App\Services\SubstituteService::class)->blockedTermsFor($request->user()->id, $familyId, $dinerIds);
    }

    /** Servings adjusted for children's portions; falls back to plain servings. */
    protected function servingEquivalent(MealPlan $plan): float
    {
        // How much of THIS dish to cook: the people's portions times this dish's share of the meal
        // (no share = 1, so a single dish behaves exactly as before). Rice uses peopleEquivalent() instead.
        return $this->peopleEquivalent($plan) * (float) ($plan->portion_share ?? 1);
    }

    /** The adult-sized portions eating this meal (children count less); the same for every dish in the slot. */
    protected function peopleEquivalent(MealPlan $plan): float
    {
        return (float) ($plan->serving_equivalents ?? $plan->servings);
    }

    /** Conservative rule: alcohol and siling labuyo are never auto-picked when a young child eats. */
    protected function hasYoungChildConflict(Recipe $recipe): bool
    {
        return $recipe->ingredients->pluck('name')->push($recipe->name)
            ->contains(fn ($term) => str_contains(strtolower((string) $term), 'alcohol') || str_contains(strtolower((string) $term), 'siling labuyo'));
    }

    /** Usable (fresh or review) pantry items for the active scope: the family's, or the user's personal ones. */
    protected function pantryFor(Request $request, ?int $familyId)
    {
        return PantryItem::whereIn('freshness_status', ['fresh', 'review'])
            ->where(fn ($query) => $familyId === null
                ? $query->where('user_id', $request->user()->id)->whereNull('family_id')
                : $query->where('family_id', $familyId))
            ->get();
    }
}
