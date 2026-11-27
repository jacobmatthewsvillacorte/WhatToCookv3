<?php

namespace Tests\Feature;

use App\Models\FamilyMember;
use App\Models\HouseholdProfile;
use App\Models\MealPlan;
use App\Models\Recipe;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Josh's full-meal planning (carb side, secondary dish, low-sugar diners) as consolidated
 * in LowSugarMealPolicy, with the owner's decisions of 2026-11-28 pinned down.
 */
class MealPlanCarbApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_low_sugar_diner_gets_only_protein_and_vegetable_dishes_without_sugar(): void
    {
        [$owner, , $family] = $this->family();
        $lola = HouseholdProfile::create(['family_id' => $family['id'], 'name' => 'Lola', 'health_conditions' => ['diabetic']]);
        $tinola = $this->recipe($owner, 'Chicken Tinola', ['chicken', 'green papaya']);
        $this->recipe($owner, 'Chicken Rice Bowl', ['chicken', 'tomato', 'rice']);
        $this->recipe($owner, 'Sweet and Sour Fish', ['fish', 'tomato', 'sugar']);

        $plans = $this->generate($owner, $family['id'], [$lola->id], '2026-08-03', '2026-08-05')->json('meal_plans');

        $this->assertNotEmpty($plans);
        $this->assertSame([$tinola->id], collect($plans)->pluck('recipe_id')->unique()->values()->all());
        $this->assertStringContainsString('not medical advice', $plans[0]['diabetic_friendly_note']);
    }

    public function test_a_normal_family_keeps_rice_and_noodle_dishes(): void
    {
        [$owner, , $family] = $this->family();
        $mika = HouseholdProfile::create(['family_id' => $family['id'], 'name' => 'Mika']);
        $riceBowl = $this->recipe($owner, 'Chicken Rice Bowl', ['chicken', 'tomato', 'rice']);

        $plans = $this->generate($owner, $family['id'], [$mika->id], '2026-08-03', '2026-08-03')->json('meal_plans');

        $this->assertSame($riceBowl->id, $plans[0]['recipe_id']);
        $this->assertNull($plans[0]['diabetic_friendly_note']);
    }

    public function test_family_drafts_carry_a_per_member_carb_side_and_a_secondary_dish(): void
    {
        [$owner, , $family] = $this->family();
        $lola = HouseholdProfile::create(['family_id' => $family['id'], 'name' => 'Lola', 'health_conditions' => ['low_sugar']]);
        $mika = HouseholdProfile::create(['family_id' => $family['id'], 'name' => 'Mika']);
        $this->recipe($owner, 'Chicken Tinola', ['chicken', 'green papaya']);

        $response = $this->generate($owner, $family['id'], [$lola->id, $mika->id], '2026-08-03', '2026-08-03');

        $response->assertJsonStructure([
            'disclaimer',
            'meal_plans' => [['meal_name', 'main_dish' => ['name', 'ingredients', 'steps'], 'secondary_dish' => ['name', 'type', 'ingredients', 'steps'],
                'carb_choice', 'include_carb', 'carb_side' => ['default', 'optional', 'per_member' => [['member_profile_id', 'member', 'carb', 'optional', 'diabetic_friendly', 'included']]],
                'estimated_carbs', 'diabetic_friendly_note']],
        ]);
        $members = collect($response->json('meal_plans.0.carb_side.per_member'))->keyBy('member');
        $this->assertTrue($members['Lola']['diabetic_friendly']);
        $this->assertFalse($members['Mika']['diabetic_friendly']);
        $this->assertSame('Chicken Tinola', $response->json('meal_plans.0.meal_name'));
    }

    public function test_a_personal_plan_has_no_carb_side_and_no_rice_in_shortages(): void
    {
        $user = User::factory()->create();
        $this->recipe($user, 'Chicken Tinola', ['chicken', 'green papaya']);

        $response = $this->actingAs($user, 'sanctum')->postJson('/api/meal-plan-batches/generate', [
            'start_date' => '2026-08-03', 'end_date' => '2026-08-03', 'meal_types' => ['dinner'], 'servings' => 2,
        ])->assertCreated();

        $this->assertNull($response->json('meal_plans.0.carb_side'));
        $this->assertNull($response->json('meal_plans.0.secondary_dish'));
        $shortageNames = collect($response->json('summary.shortages'))->pluck('name')->map(fn ($n) => strtolower($n));
        $this->assertFalse($shortageNames->contains(fn ($n) => str_contains($n, 'rice')), 'no automatic rice for a plan without a chosen carb side');
    }

    public function test_a_chosen_family_carb_side_counts_toward_shortages(): void
    {
        [$owner, , $family] = $this->family();
        $mika = HouseholdProfile::create(['family_id' => $family['id'], 'name' => 'Mika']);
        $this->recipe($owner, 'Chicken Tinola', ['chicken', 'green papaya']);

        $response = $this->generate($owner, $family['id'], [$mika->id], '2026-08-03', '2026-08-03');

        $shortageNames = collect($response->json('summary.shortages'))->pluck('name')->map(fn ($n) => strtolower($n));
        $this->assertTrue($shortageNames->contains('white rice'));
    }

    public function test_carb_choice_and_include_carb_are_validated_and_include_carb_false_skips_everyone(): void
    {
        [$owner, , $family] = $this->family();
        $lola = HouseholdProfile::create(['family_id' => $family['id'], 'name' => 'Lola']);
        $mika = HouseholdProfile::create(['family_id' => $family['id'], 'name' => 'Mika']);
        $this->recipe($owner, 'Chicken Tinola', ['chicken', 'green papaya']);
        $response = $this->generate($owner, $family['id'], [$lola->id, $mika->id], '2026-08-03', '2026-08-03');
        $batchId = $response->json('batch.id');
        $mealId = $response->json('meal_plans.0.id');

        $this->actingAs($owner, 'sanctum')->patchJson("/api/meal-plan-batches/{$batchId}/meals/{$mealId}", ['carb_choice' => 'pizza'])
            ->assertUnprocessable()->assertJsonValidationErrors('carb_choice');
        $this->actingAs($owner, 'sanctum')->patchJson("/api/meal-plan-batches/{$batchId}/meals/{$mealId}", ['include_carb' => 'maybe'])
            ->assertUnprocessable()->assertJsonValidationErrors('include_carb');

        $updated = $this->actingAs($owner, 'sanctum')->patchJson("/api/meal-plan-batches/{$batchId}/meals/{$mealId}", ['include_carb' => false, 'carb_choice' => 'brown_rice'])
            ->assertOk()->json('meal_plans.0');
        $this->assertFalse($updated['include_carb']);
        $this->assertSame('brown_rice', $updated['carb_choice']);
        $this->assertSame([false, false], collect($updated['carb_side']['per_member'])->pluck('included')->all());
    }

    public function test_carb_choices_must_belong_to_the_selected_diners(): void
    {
        [$owner, , $family] = $this->family();
        $mika = HouseholdProfile::create(['family_id' => $family['id'], 'name' => 'Mika']);
        $stranger = HouseholdProfile::create(['family_id' => $family['id'], 'name' => 'Not eating']);
        $recipe = $this->recipe($owner, 'Chicken Tinola', ['chicken', 'green papaya']);

        $this->actingAs($owner, 'sanctum')->postJson('/api/meal-plans', [
            'recipe_id' => $recipe->id, 'family_id' => $family['id'], 'planned_date' => '2026-08-03', 'meal_type' => 'dinner',
            'servings' => 1, 'diner_profile_ids' => [$mika->id],
            'carb_side' => ['default' => '1 cup steamed rice', 'optional' => true, 'per_member' => [[
                'member_profile_id' => $stranger->id, 'member' => 'Not eating', 'carb' => 'rice', 'optional' => true, 'diabetic_friendly' => false,
            ]]],
        ])->assertUnprocessable()->assertJsonValidationErrors('carb_side');
    }

    public function test_the_household_owner_can_open_a_members_draft_but_other_members_cannot(): void
    {
        [$owner, $member, $family] = $this->family();
        $third = User::factory()->create();
        FamilyMember::create(['family_id' => $family['id'], 'user_id' => $third->id, 'role' => 'member', 'status' => 'accepted']);
        $mika = HouseholdProfile::create(['family_id' => $family['id'], 'name' => 'Mika']);
        $this->recipe($owner, 'Chicken Tinola', ['chicken', 'green papaya']);

        $batchId = $this->generate($member, $family['id'], [$mika->id], '2026-08-03', '2026-08-03')->json('batch.id');

        $this->actingAs($member, 'sanctum')->getJson("/api/meal-plan-batches/{$batchId}")->assertOk();
        $this->actingAs($owner, 'sanctum')->getJson("/api/meal-plan-batches/{$batchId}")->assertOk();
        $this->actingAs($third, 'sanctum')->getJson("/api/meal-plan-batches/{$batchId}")->assertForbidden();
    }

    public function test_the_health_picker_values_live_in_health_conditions_and_stay_private(): void
    {
        [$owner, $member, $family] = $this->family();
        $profile = $this->actingAs($owner, 'sanctum')->postJson("/api/families/{$family['id']}/household-profiles", [
            'name' => 'Lola', 'health_conditions' => ['diabetic'],
        ])->assertCreated()->json('household_profile');

        $this->assertSame(['diabetic'], HouseholdProfile::find($profile['id'])->health_conditions);
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('household_profiles', 'health_condition'), 'one source of truth: no separate column');
        $seenByMember = collect($this->actingAs($member, 'sanctum')->getJson("/api/families/{$family['id']}/household-profiles")->json('household_profiles'))
            ->firstWhere('id', $profile['id']);
        $this->assertEmpty($seenByMember['health_conditions'] ?? null, 'health data is hidden unless shared');
    }

    public function test_meal_plan_index_query_count_does_not_grow_per_plan(): void
    {
        [$owner, , $family] = $this->family();
        $mika = HouseholdProfile::create(['family_id' => $family['id'], 'name' => 'Mika']);
        $this->recipe($owner, 'Chicken Tinola', ['chicken', 'green papaya']);
        $batchId = $this->generate($owner, $family['id'], [$mika->id], '2026-08-03', '2026-08-09')->json('batch.id');
        $this->actingAs($owner, 'sanctum')->postJson("/api/meal-plan-batches/{$batchId}/save")->assertOk();
        $this->assertSame(7, MealPlan::where('status', 'scheduled')->count());

        $queries = 0;
        \Illuminate\Support\Facades\DB::listen(function () use (&$queries) { $queries++; });
        $this->actingAs($owner, 'sanctum')->getJson("/api/meal-plans?family_id={$family['id']}&start_date=2026-08-03&end_date=2026-08-09")
            ->assertOk()->assertJsonCount(7);

        // meal_name / main_dish / secondary_dish must come from eager-loaded recipes, not one query per plan.
        $this->assertLessThanOrEqual(10, $queries, "meal-plan index ran $queries queries for 7 plans");
    }

    public function test_a_family_plan_rotates_side_dishes_instead_of_repeating_one(): void
    {
        [$owner, , $family] = $this->family();
        $mika = HouseholdProfile::create(['family_id' => $family['id'], 'name' => 'Mika']);
        $this->recipe($owner, 'Chicken Tinola', ['chicken', 'green papaya']);

        $sides = collect($this->generate($owner, $family['id'], [$mika->id], '2026-08-03', '2026-08-06')->json('meal_plans'))
            ->sortBy('planned_date')->pluck('secondary_dish.name')->values();

        $this->assertCount(4, $sides);
        foreach ($sides->sliding(2) as $pair) {
            $this->assertNotSame($pair->first(), $pair->last(), 'back-to-back meals get different sides');
        }
    }

    private function generate(User $user, int $familyId, array $dinerIds, string $start, string $end)
    {
        return $this->actingAs($user, 'sanctum')->postJson('/api/meal-plan-batches/generate', [
            'family_id' => $familyId, 'start_date' => $start, 'end_date' => $end,
            'meal_types' => ['dinner'], 'diner_profile_ids' => $dinerIds,
        ])->assertCreated();
    }

    private function family(): array
    {
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $family = $this->actingAs($owner, 'sanctum')->postJson('/api/families', ['name' => 'Santos'])->json();
        FamilyMember::create(['family_id' => $family['id'], 'user_id' => $member->id, 'role' => 'member', 'status' => 'accepted']);

        return [$owner, $member, $family];
    }

    private function recipe(User $user, string $name, array $ingredients): Recipe
    {
        $recipe = Recipe::create(['name' => $name, 'instructions' => "1. Prepare.\n2. Cook.", 'servings' => 2, 'created_by' => $user->id]);
        foreach ($ingredients as $ingredient) {
            $recipe->ingredients()->create(['name' => $ingredient, 'quantity' => '1', 'unit' => 'cup']);
        }

        return $recipe;
    }
}
