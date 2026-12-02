<?php

namespace Tests\Feature;

use App\Models\MealPlan;
use App\Models\Recipe;
use App\Models\User;
use App\Services\MealStructurePlanner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MealDishesTest extends TestCase
{
    use RefreshDatabase;

    private function recipe(string $name, array $ingredients): Recipe
    {
        $recipe = Recipe::create(['name' => $name, 'instructions' => 'Cook.', 'servings' => 4, 'prep_time' => 10, 'cook_time' => 20, 'calories' => 300, 'protein' => 15, 'carbs' => 30, 'fat' => 8]);
        $recipe->ingredients()->createMany(array_map(fn ($ingredient) => ['name' => $ingredient, 'quantity' => '1', 'unit' => 'pc'], $ingredients));

        return $recipe->load('ingredients');
    }

    public function test_dish_kinds_and_how_many_dishes_each_group_size_gets(): void
    {
        $planner = app(MealStructurePlanner::class);
        $adobo = $this->recipe('Pork Adobo', ['pork', 'soy sauce', 'vinegar']);
        $kangkong = $this->recipe('Ginisang Kangkong', ['kangkong', 'garlic']);
        $sinigang = $this->recipe('Sinigang na Baboy', ['pork', 'kangkong', 'tamarind']);

        $this->assertSame('ulam', $planner->role($adobo));
        $this->assertSame('vegetable', $planner->role($kangkong));
        $this->assertSame('soup', $planner->role($sinigang));
        $this->assertFalse($planner->isComplete($adobo));
        $this->assertTrue($planner->isComplete($sinigang));            // protein and vegetables in one pot

        // On your own or two of you: one ulam is fine. A group wants more. A one-pot dish needs one fewer.
        $this->assertSame(1, $planner->recommendedDishCount(1, $adobo));
        $this->assertSame(1, $planner->recommendedDishCount(2, $adobo));
        $this->assertSame(2, $planner->recommendedDishCount(3, $adobo));
        $this->assertSame(2, $planner->recommendedDishCount(6.5, $adobo));
        $this->assertSame(3, $planner->recommendedDishCount(9, $adobo));
        $this->assertSame(1, $planner->recommendedDishCount(4, $sinigang));
        $this->assertSame(1, $planner->recommendedDishCount(6, $sinigang));
        $this->assertSame(2, $planner->recommendedDishCount(9, $sinigang));   // a big group still wants variety

        // Shares: 3 dishes are not 3 full batches.
        $this->assertSame(1.0, $planner->shareFor('ulam', 1));
        $this->assertSame(0.5, $planner->shareFor('ulam', 3));
        $this->assertSame(0.4, $planner->shareFor('vegetable', 3));
        $this->assertSame(0.4, $planner->shareFor('ulam', 99));                // capped at 4 dishes

        // What to add next to the main: vegetables when it has none, a soup after that.
        $this->assertSame(['vegetable', 'soup'], $planner->wantedRoles($adobo, 3));
        $this->assertSame(['ulam'], $planner->wantedRoles($sinigang, 2));
    }

    public function test_generation_makes_one_dish_for_a_one_pot_meal_and_more_for_a_big_group_or_when_asked(): void
    {
        $user = User::factory()->create();
        $this->recipe('Sinigang na Baboy', ['pork', 'kangkong', 'tamarind']);
        $this->recipe('Chicken Tinola', ['chicken', 'papaya', 'ginger']);
        $generate = fn (array $extra) => $this->actingAs($user, 'sanctum')->postJson('/api/meal-plan-batches/generate', $extra + [
            'start_date' => '2026-08-03', 'end_date' => '2026-08-03', 'meal_types' => ['dinner'],
        ])->assertCreated();

        $generate(['servings' => 6]);                                          // one-pot dish, 6 people: one dish
        $this->assertSame(1, MealPlan::count());

        MealPlan::query()->delete();
        $generate(['servings' => 10]);                                         // 10 people: variety even with a one-pot dish
        $this->assertSame(2, MealPlan::count());

        MealPlan::query()->delete();
        $generate(['servings' => 2, 'dishes_per_meal' => '2']);                // asked for 2 whatever the size
        $plans = MealPlan::orderBy('dish_order')->get();
        $this->assertSame([1, 2], $plans->pluck('dish_order')->all());
        $this->assertTrue($plans[0]->include_carb);
        $this->assertFalse($plans[1]->include_carb);                           // rice belongs to the main dish
        $this->assertNull($plans[1]->secondary_dish);
        $this->assertNotSame($plans[0]->recipe_id, $plans[1]->recipe_id);
        $this->assertEquals([0.5, 0.5], $plans->map(fn ($plan) => (float) $plan->portion_share)->all());   // both are soups: 50% each with 2 dishes
    }

    public function test_a_meal_with_several_dishes_is_built_around_an_ulam_not_a_plain_vegetable_dish(): void
    {
        $user = User::factory()->create();
        $this->recipe('Ginisang Kangkong', ['kangkong', 'garlic']);
        $this->recipe('Pork Adobo', ['pork', 'soy sauce']);
        $this->recipe('Fried Tilapia', ['tilapia', 'salt']);

        $this->actingAs($user, 'sanctum')->postJson('/api/meal-plan-batches/generate', [
            'start_date' => '2026-08-03', 'end_date' => '2026-08-03', 'meal_types' => ['dinner'], 'servings' => 4, 'dishes_per_meal' => '3',
        ])->assertCreated();

        $main = MealPlan::where('dish_order', 1)->first();
        $this->assertNotSame('Ginisang Kangkong', $main->recipe->name);          // the vegetable dish is an extra, not the main
        $this->assertTrue(MealPlan::with('recipe')->get()->contains(fn ($plan) => $plan->recipe->name === 'Ginisang Kangkong' && $plan->dish_order > 1));
    }

    public function test_dish_kinds_ignore_seasonings_and_look_alike_words(): void
    {
        $planner = app(MealStructurePlanner::class);
        // Fish sauce and shrimp paste are seasonings, eggplant is not an egg, string beans are a vegetable.
        $kangkong = $this->recipe('Ginisang Kangkong', ['kangkong', 'garlic', 'fish sauce']);
        $talong = $this->recipe('Ensaladang Talong', ['eggplant', 'tomato', 'onion']);
        $pinakbet = $this->recipe('Pinakbet', ['squash', 'ampalaya', 'okra', 'eggplant', 'shrimp paste']);
        $sitaw = $this->recipe('Adobong Sitaw', ['string beans', 'garlic', 'soy sauce']);
        $sitawPork = $this->recipe('Adobong Sitaw at Baboy', ['string beans', 'pork', 'soy sauce']);
        $broth = $this->recipe('Gulay na Sabaw', ['kangkong', 'chicken broth cubes']);

        foreach ([$kangkong, $talong, $pinakbet, $sitaw, $broth] as $vegetableDish) {
            $this->assertFalse($planner->hasProtein($vegetableDish), $vegetableDish->name);
            $this->assertFalse($planner->isComplete($vegetableDish), $vegetableDish->name);
        }
        $this->assertSame('vegetable', $planner->role($kangkong));
        $this->assertSame('vegetable', $planner->role($talong));
        $this->assertSame('vegetable', $planner->role($sitaw));
        $this->assertTrue($planner->hasProtein($sitawPork));
        $this->assertTrue($planner->isComplete($sitawPork));
        $this->assertSame(2, $planner->recommendedDishCount(4, $kangkong));          // not mistaken for a one-pot meal
        $this->assertSame('ulam', $planner->role($this->recipe('Beef Stew', ['beef', 'potato'])));   // a thick stew is not a sabaw
    }

    public function test_an_extra_dish_in_a_household_meal_is_eaten_by_the_same_people_and_checked_for_all_of_them(): void
    {
        $owner = User::factory()->create();
        $family = $this->actingAs($owner, 'sanctum')->postJson('/api/families', ['name' => 'Santos'])->assertCreated()->json();
        $ana = \App\Models\HouseholdProfile::create(['family_id' => $family['id'], 'name' => 'Ana', 'relation' => 'Adult']);
        $ben = \App\Models\HouseholdProfile::create(['family_id' => $family['id'], 'name' => 'Ben', 'relation' => 'Adult', 'allergies' => ['shrimp']]);
        $adobo = $this->recipe('Pork Adobo', ['pork', 'soy sauce']);
        $shrimp = $this->recipe('Ginataang Hipon', ['shrimp', 'coconut milk']);
        $kangkong = $this->recipe('Ginisang Kangkong', ['kangkong', 'garlic']);
        $post = fn (Recipe $recipe, array $diners) => $this->actingAs($owner, 'sanctum')->postJson('/api/meal-plans', [
            'recipe_id' => $recipe->id, 'family_id' => $family['id'], 'planned_date' => '2026-08-03', 'meal_type' => 'dinner', 'diner_profile_ids' => $diners,
        ]);

        $main = $post($adobo, [$ana->id, $ben->id])->assertCreated()->json();
        // Asking for only Ana does not get a shrimp dish past Ben's allergy: the extra dish takes the main dish's diners.
        $post($shrimp, [$ana->id])->assertUnprocessable();
        $extra = $post($kangkong, [$ana->id])->assertCreated()->json();

        $this->assertSame([$ana->id, $ben->id], $extra['diner_profile_ids']);
        $this->assertEquals($main['serving_equivalents'], $extra['serving_equivalents']);
        $this->assertFalse($extra['include_carb']);
    }

    public function test_moving_deleting_and_the_four_dish_limit_keep_a_meal_in_order(): void
    {
        $user = User::factory()->create();
        $recipes = collect(['Pork Adobo', 'Fried Tilapia', 'Egg and Tomato', 'Ginisang Kangkong', 'Chicken Inasal', 'Beef Tapa'])
            ->map(fn ($name, $i) => $this->recipe($name, [['pork', 'tilapia', 'egg', 'kangkong', 'chicken', 'beef'][$i], 'salt']));
        $add = fn (Recipe $recipe, string $type, string $date = '2026-08-03') => $this->actingAs($user, 'sanctum')->postJson('/api/meal-plans', [
            'recipe_id' => $recipe->id, 'planned_date' => $date, 'meal_type' => $type, 'servings' => 2,
        ]);
        $full = [$add($recipes[0], 'dinner')->json(), $add($recipes[1], 'dinner')->json(), $add($recipes[2], 'dinner')->json(), $add($recipes[3], 'dinner')->json()];
        $lunch = $add($recipes[4], 'lunch')->json();
        $lunchExtra = $add($recipes[5], 'lunch')->json();

        // A fifth dish cannot be moved into a full meal.
        $this->actingAs($user, 'sanctum')->putJson('/api/meal-plans/'.$lunchExtra['id'], ['meal_type' => 'dinner'])->assertUnprocessable();
        $this->assertSame(4, MealPlan::where('meal_type', 'dinner')->count());

        // An extra dish moved into an empty meal becomes its main dish and gets rice.
        $moved = $this->actingAs($user, 'sanctum')->putJson('/api/meal-plans/'.$lunchExtra['id'], ['meal_type' => 'breakfast'])->assertOk()->json();
        $this->assertSame(1, $moved['dish_order']);
        $this->assertTrue($moved['include_carb']);
        $this->assertNull(MealPlan::find($lunch['id'])->portion_share);                          // the lunch has one dish again

        // Deleting the main dish passes rice to the next dish.
        $this->actingAs($user, 'sanctum')->deleteJson('/api/meal-plans/'.$full[0]['id'])->assertNoContent();
        $newMain = MealPlan::where('meal_type', 'dinner')->orderBy('dish_order')->first();
        $this->assertSame(1, $newMain->dish_order);
        $this->assertTrue($newMain->include_carb);
        $this->assertSame([1, 2, 3], MealPlan::where('meal_type', 'dinner')->orderBy('dish_order')->pluck('dish_order')->all());
    }

    public function test_editing_a_draft_dish_never_adds_an_automatic_side_or_a_second_rice_line(): void
    {
        $owner = User::factory()->create();
        $family = $this->actingAs($owner, 'sanctum')->postJson('/api/families', ['name' => 'Santos'])->assertCreated()->json();
        $ana = \App\Models\HouseholdProfile::create(['family_id' => $family['id'], 'name' => 'Ana', 'relation' => 'Adult']);
        $this->recipe('Pork Adobo', ['pork', 'soy sauce']);
        $this->recipe('Ginisang Kangkong', ['kangkong', 'garlic']);
        $this->recipe('Fried Tilapia', ['tilapia', 'salt']);

        $batch = $this->actingAs($owner, 'sanctum')->postJson('/api/meal-plan-batches/generate', [
            'family_id' => $family['id'], 'start_date' => '2026-08-03', 'end_date' => '2026-08-03', 'meal_types' => ['dinner'],
            'diner_profile_ids' => [$ana->id], 'dishes_per_meal' => '2',
        ])->assertCreated()->json();
        $drafts = collect($batch['meal_plans'])->sortBy('dish_order')->values();
        $this->assertCount(2, $drafts);
        $this->assertNull($drafts[0]['secondary_dish']);                                          // the second dish replaces the automatic side
        $extraId = $drafts[1]['id'];

        $this->actingAs($owner, 'sanctum')->patchJson("/api/meal-plan-batches/{$batch['batch']['id']}/meals/{$extraId}", ['servings' => 2, 'include_carb' => true])->assertOk();

        $extra = MealPlan::find($extraId);
        $this->assertNull($extra->secondary_dish);
        $this->assertFalse($extra->include_carb);                                                 // rice stays with the main dish
        $this->assertNull(MealPlan::where('meal_plan_batch_id', $batch['batch']['id'])->where('dish_order', 1)->first()->secondary_dish);
    }

    public function test_a_second_dish_can_be_added_to_a_slot_up_to_four_and_amounts_follow_the_number_of_dishes(): void
    {
        $user = User::factory()->create();
        $recipes = [
            $this->recipe('Pork Adobo', ['pork', 'soy sauce']),
            $this->recipe('Ginisang Kangkong', ['kangkong', 'garlic']),
            $this->recipe('Fried Tilapia', ['tilapia', 'salt']),
            $this->recipe('Egg and Tomato', ['egg', 'tomato']),
            $this->recipe('Sauteed Pechay', ['pechay', 'garlic']),
        ];
        $add = fn (Recipe $recipe) => $this->actingAs($user, 'sanctum')->postJson('/api/meal-plans', [
            'recipe_id' => $recipe->id, 'planned_date' => '2026-08-03', 'meal_type' => 'dinner', 'servings' => 4,
        ]);

        $first = $add($recipes[0])->assertCreated()->json();
        $this->assertSame(1, $first['dish_order']);
        $this->assertNull($first['portion_share']);                            // a single dish is cooked for everyone, as before

        $second = $add($recipes[1])->assertCreated()->json();
        $this->assertSame(2, $second['dish_order']);
        $this->assertFalse($second['include_carb']);
        $list = $this->actingAs($user, 'sanctum')->getJson('/api/meal-plans')->assertOk()->json();
        $this->assertEquals([0.65, 0.5], collect($list)->pluck('portion_share')->map(fn ($share) => (float) $share)->all());   // ulam, vegetable (2 dishes)
        $this->assertEquals([2.6, 2.0], collect($list)->pluck('cook_servings')->all());                                           // 4 x 0.65, 4 x 0.5

        $add($recipes[2])->assertCreated();
        $add($recipes[3])->assertCreated();
        $add($recipes[4])->assertUnprocessable();                              // at most 4 dishes
        $this->assertSame(4, MealPlan::count());

        // Taking a dish away renumbers the rest and scales the amounts back up.
        $this->actingAs($user, 'sanctum')->deleteJson('/api/meal-plans/'.$first['id'])->assertNoContent();
        $left = MealPlan::orderBy('dish_order')->get();
        $this->assertSame([1, 2, 3], $left->pluck('dish_order')->all());
        $this->assertEquals([0.4, 0.5, 0.5], $left->map(fn ($plan) => (float) $plan->portion_share)->all());   // vegetable 0.4, ulam 0.5, ulam 0.5 (3 dishes)
    }

    public function test_an_amount_set_by_hand_is_kept_and_a_light_or_crowded_meal_says_so(): void
    {
        $user = User::factory()->create();
        $adobo = $this->recipe('Pork Adobo', ['pork', 'soy sauce']);
        $kangkong = $this->recipe('Ginisang Kangkong', ['kangkong', 'garlic']);
        $post = fn (Recipe $recipe, int $servings) => $this->actingAs($user, 'sanctum')->postJson('/api/meal-plans', [
            'recipe_id' => $recipe->id, 'planned_date' => '2026-08-03', 'meal_type' => 'lunch', 'servings' => $servings,
        ])->assertCreated()->json();

        $main = $post($adobo, 6);                                              // 6 people eat one ulam: a little light
        $slot = $this->actingAs($user, 'sanctum')->getJson('/api/meal-plans')->json();
        $this->assertSame('light', $slot[0]['slot_balance']['status']);

        $extra = $post($kangkong, 6);
        $this->actingAs($user, 'sanctum')->putJson('/api/meal-plans/'.$main['id'], ['portion_share' => 0.9])->assertOk();
        $this->actingAs($user, 'sanctum')->postJson('/api/meal-plans', ['recipe_id' => $kangkong->id, 'planned_date' => '2026-08-03', 'meal_type' => 'lunch', 'servings' => 6]); // triggers a rebalance
        $this->assertEquals(0.9, (float) MealPlan::find($main['id'])->portion_share);          // the hand-set amount survived
        $this->assertTrue(MealPlan::find($main['id'])->portion_custom);

        // Back to the suggestion.
        $this->actingAs($user, 'sanctum')->putJson('/api/meal-plans/'.$main['id'], ['portion_share' => null])->assertOk();
        $this->assertFalse(MealPlan::find($main['id'])->portion_custom);
        $this->assertEquals(0.5, (float) MealPlan::find($main['id'])->portion_share);          // 3 dishes now: ulam 0.5

        $this->actingAs($user, 'sanctum')->putJson('/api/meal-plans/'.$main['id'], ['portion_share' => 5])->assertUnprocessable();   // limited to 0.2 to 2
    }
}
