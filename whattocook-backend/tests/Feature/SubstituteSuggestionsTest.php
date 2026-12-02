<?php

namespace Tests\Feature;

use App\Models\Family;
use App\Models\FamilyMember;
use App\Models\HouseholdProfile;
use App\Models\PantryItem;
use App\Models\Profile;
use App\Models\Recipe;
use App\Models\ShoppingList;
use App\Models\User;
use App\Services\FoodSafetyTaxonomy;
use App\Services\SubstituteService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SubstituteSuggestionsTest extends TestCase
{
    use RefreshDatabase;

    private function names(string $ingredient, array $avoid = [], array $pantry = [], $quantity = 2, ?string $unit = 'cup'): array
    {
        $blocked = app(FoodSafetyTaxonomy::class)->blockedTerms([(object) ['allergies' => $avoid, 'dietary_restrictions' => []]]);
        $items = collect($pantry)->map(fn ($name) => (object) ['name' => $name]);

        return app(SubstituteService::class)->optionsFor($ingredient, $quantity, $unit, $items, $blocked);
    }

    public function test_a_known_ingredient_gets_swaps_with_the_amount_converted_from_the_recipe(): void
    {
        $options = $this->names('Soy sauce', [], [], 2, 'cup');

        $this->assertSame(['tamari', 'coconut aminos'], array_column($options, 'name'));
        $this->assertEquals(2.0, $options[0]['amount']);
        $this->assertSame('cup', $options[0]['unit']);
        $this->assertTrue($options[0]['approximate']);
        // 1 lemon is not "1 calamansi": no amount is invented when the ratio is not a simple one.
        $calamansi = $this->names('calamansi', [], [], 6, 'pc');
        $this->assertNull($calamansi[0]['amount']);
        $this->assertNotSame('', $calamansi[0]['note']);
        $this->assertSame([], $this->names('some unknown ingredient'));
    }

    public function test_a_swap_is_hidden_when_a_diner_avoids_it_or_what_it_is_made_from(): void
    {
        // Tamari is soy: it is not obvious from the name, so the catalog says what it contains.
        $this->assertSame(['coconut aminos'], array_column($this->names('soy sauce', ['soy']), 'name'));
        // Vegetarian blocks meat and fish; halal blocks pork.
        $this->assertSame(['firm tofu'], array_column($this->names('pork', ['vegetarian']), 'name'));
        $this->assertSame(['chicken', 'beef', 'firm tofu'], array_column($this->names('pork', []), 'name'));
        $this->assertSame(['firm tofu', 'fish fillet'], array_column($this->names('chicken', ['halal']), 'name'));
        $this->assertSame(['firm tofu'], array_column($this->names('chicken', ['vegetarian']), 'name'));
        // Vegan: no egg-based, dairy or honey swaps. Milk allergy hides milk swaps.
        $this->assertSame(['brown sugar'], array_column($this->names('sugar', ['vegan']), 'name'));
        $this->assertNotContains('evaporated milk', array_column($this->names('coconut milk', ['milk']), 'name'));
        // Peanut allergy: the cashew swap is hidden under a tree-nut avoidance, the seed swap remains.
        $this->assertSame(['sunflower seeds'], array_column($this->names('peanut', ['tree nut']), 'name'));
        // A diner who avoids garlic must not get "garlic powder".
        $this->assertSame([], $this->names('garlic', ['garlic']));
    }

    public function test_review_findings_gluten_spelling_variants_umbrella_words_and_look_alikes(): void
    {
        $names = fn (string $ingredient, array $avoid) => array_column($this->names($ingredient, $avoid), 'name');

        // Soy sauce and many tamari carry wheat: never offered to someone avoiding gluten or wheat.
        $this->assertNotContains('soy sauce', $names('fish sauce', ['gluten']));
        $this->assertNotContains('soy sauce', $names('oyster sauce', ['wheat']));
        $this->assertNotContains('tamari', $names('soy sauce', ['gluten']));
        // Plurals and spelling variants of what a diner avoids.
        $this->assertNotContains('tamari', $names('soy sauce', ['soya']));
        $this->assertNotContains('oat milk', $names('milk', ['oats']));
        $this->assertNotContains('tomato sauce', $names('tomato', ['tomatoes']));
        $this->assertNotContains('potato starch', $names('cornstarch', ['potatoes']));
        // Umbrella words.
        $this->assertSame(['firm tofu'], $names('chicken', ['meat']));
        $this->assertNotContains('beef', $names('pork', ['red meat']));
        $this->assertNotContains('chicken', $names('pork', ['poultry']));
        $this->assertNotContains('fish sauce', $names('bagoong', ['seafood']));
        $this->assertSame([], $names('calamansi', ['citrus']));
        $this->assertSame([], $names('onion', ['allium']));
        $this->assertNotContains('margarine', $names('butter', ['dairy']));
        $this->assertNotContains('evaporated milk', $names('coconut milk', ['lactose']));
        // Look-alike products are not the meat or flour they contain.
        foreach (['chicken cubes', 'chicken liver', 'chicken egg', 'corned beef', 'pork and beans', 'flour tortilla'] as $other) {
            $this->assertSame([], $this->names($other), $other);
        }
        // The per-fruit calamansi ratio is not applied to spoons.
        $this->assertNull($this->names('lemon', [], [], 2, 'tbsp')[1]['amount']);
    }

    public function test_second_review_other_names_for_an_allergen_and_wrong_groups(): void
    {
        $names = fn (string $ingredient, array $avoid) => array_column($this->names($ingredient, $avoid), "name");

        $this->assertNotContains("soy sauce", $names("fish sauce", ["soybeans"]));          // soybean = soy
        $this->assertNotContains("silken tofu", $names("egg", ["soybean"]));
        $this->assertNotContains("flax egg", $names("egg", ["flaxseed"]));                  // flaxseed / linseed = flax
        $this->assertNotContains("flax egg", $names("egg", ["linseed"]));
        $this->assertNotContains("fish sauce", $names("bagoong", ["anchovy"]));
        $this->assertNotContains("vegetable broth", $names("chicken broth", ["celery"]));
        $this->assertNotContains("vegetable broth", $names("chicken broth", ["garlic"]));
        foreach (["pork cubes bouillon", "pork liver", "shrimp sauce", "chicken sauce"] as $other) {
            $this->assertSame([], $this->names($other), $other);
        }
        // "Fresh Milk" in the pantry is the swap "fresh milk".
        $this->assertTrue($this->names("evaporated milk", [], ["Fresh Milk"])[0]["in_pantry"]);
    }

    public function test_swaps_in_the_pantry_come_first_and_only_an_exact_ingredient_counts(): void
    {
        $options = $this->names('soy sauce', [], ['Coconut aminos (bottle)']);
        $this->assertSame('coconut aminos', $options[0]['name']);
        $this->assertTrue($options[0]['in_pantry']);
        $this->assertFalse($options[1]['in_pantry']);

        // "fish sauce" shares the word "sauce" with "soy sauce" but is not the same thing.
        $fish = $this->names('oyster sauce', [], ['Fish sauce']);
        $this->assertFalse($fish[0]['in_pantry']);
    }

    public function test_the_closest_group_wins_and_look_alike_names_do_not_match(): void
    {
        $this->assertSame('coconut cream', $this->names('coconut milk')[0]['name']);          // not the plain "milk" group
        $this->assertSame([], $this->names('peanut butter'));                                 // not "butter", not "peanut"
        $this->assertSame([], $this->names('egg noodles'));                                   // not "egg"
        $this->assertSame([], $this->names('lemon grass'));                                   // not "lemon"
        $this->assertSame('sweet potato', $this->names('Potatoes')[0]['name']);               // plural
        $this->assertSame('tomato sauce', $this->names('Tomatoes')[0]['name']);              // "oes" plural
        $this->assertSame('garlic powder', $this->names('minced garlic')[0]['name']);         // preparation words ignored
        $this->assertSame(['soy sauce', 'fish sauce'], array_column($this->names('bagoong'), 'name')); // Filipino names
        $this->assertSame('chicken broth', $this->names('beef broth')[0]['name']);           // "broth" beats plain "beef"
    }

    public function test_it_never_offers_the_ingredient_itself(): void
    {
        $this->assertNotContains('white vinegar', array_column($this->names('white vinegar'), 'name'));
        $this->assertContains('apple cider vinegar', array_column($this->names('white vinegar'), 'name'));
    }

    private function recipeWith(array $ingredients): Recipe
    {
        $recipe = Recipe::create(['name' => 'Test dish', 'instructions' => 'Cook.', 'servings' => 2, 'prep_time' => 10, 'cook_time' => 20, 'calories' => 300, 'protein' => 15, 'carbs' => 30, 'fat' => 8]);
        $recipe->ingredients()->createMany($ingredients);

        return $recipe;
    }

    public function test_the_match_endpoint_filters_swaps_for_the_signed_in_person_and_only_for_missing_items(): void
    {
        $user = User::factory()->create();
        Profile::forceCreate(['user_id' => $user->id, 'allergies' => ['soy']]);
        PantryItem::create(['user_id' => $user->id, 'name' => 'Coconut aminos', 'quantity' => '1', 'quantity_value' => 1, 'unit' => 'bottle', 'freshness_status' => 'fresh']);
        PantryItem::create(['user_id' => $user->id, 'name' => 'Chicken', 'quantity' => '1', 'quantity_value' => 1, 'unit' => 'kg', 'freshness_status' => 'fresh']);
        $recipe = $this->recipeWith([
            ['name' => 'Chicken', 'quantity' => '1', 'unit' => 'kg'],
            ['name' => 'Soy sauce', 'quantity' => '1/2', 'unit' => 'cup'],
        ]);

        $response = $this->actingAs($user, 'sanctum')->getJson("/api/recipes/{$recipe->id}/match")->assertOk();

        $missing = collect($response->json('missing_ingredients'))->firstWhere('name', 'Soy sauce');
        $this->assertSame(['coconut aminos'], $missing['substitutes']);
        $this->assertTrue($missing['substitute_options'][0]['in_pantry']);
        $this->assertEquals(0.5, $missing['substitute_options'][0]['amount']);
        // Chicken is covered by the pantry, so no swap is worked out for it.
        $chicken = collect($response->json('available_ingredients'))->firstWhere('name', 'Chicken');
        $this->assertSame([], $chicken['substitute_options']);
    }

    public function test_meal_details_use_only_the_diners_restrictions_not_the_whole_household(): void
    {
        $owner = User::factory()->create();
        $family = Family::create(['name' => 'Home', 'owner_id' => $owner->id]);
        FamilyMember::create(['family_id' => $family->id, 'user_id' => $owner->id, 'role' => 'owner', 'status' => 'accepted']);
        $soyAllergic = HouseholdProfile::create(['family_id' => $family->id, 'name' => 'Ana', 'relation' => 'Child', 'allergies' => ['soy'], 'visible_to_family' => false]);
        $eater = HouseholdProfile::create(['family_id' => $family->id, 'name' => 'Ben', 'relation' => 'Adult']);
        $recipe = $this->recipeWith([['name' => 'Soy sauce', 'quantity' => '1', 'unit' => 'cup']]);

        $plan = $this->actingAs($owner, 'sanctum')->postJson('/api/meal-plans', [
            'recipe_id' => $recipe->id, 'planned_date' => today()->toDateString(), 'meal_type' => 'dinner', 'servings' => 2,
            'family_id' => $family->id, 'diner_profile_ids' => [$eater->id],
        ])->assertCreated()->json();
        $ingredient = $this->actingAs($owner, 'sanctum')->getJson("/api/meal-plans/{$plan['id']}/preflight")->assertOk()->json('ingredients.0');
        $this->assertSame(['tamari', 'coconut aminos'], $ingredient['substitutes']);         // Ben can eat soy

        $plan = $this->actingAs($owner, 'sanctum')->postJson('/api/meal-plans', [
            'recipe_id' => $recipe->id, 'planned_date' => today()->addDay()->toDateString(), 'meal_type' => 'dinner', 'servings' => 2,
            'family_id' => $family->id, 'diner_profile_ids' => [$eater->id, $soyAllergic->id],
        ]);
        if ($plan->status() === 201) {
            $ingredient = $this->actingAs($owner, 'sanctum')->getJson('/api/meal-plans/'.$plan->json('id').'/preflight')->assertOk()->json('ingredients.0');
            $this->assertSame(['coconut aminos'], $ingredient['substitutes']);               // Ana is eating too, and the swap hides soy
        } else {
            // The planner refuses a soy sauce recipe for Ana, which is also correct: the swap list is never reached.
            $this->assertContains($plan->status(), [409, 422]);
        }
    }

    private function listUrl(Recipe $recipe): string
    {
        return "/api/recipes/{$recipe->id}/shopping-list";
    }

    public function test_a_chosen_swap_goes_on_the_shopping_list_instead_of_the_original(): void
    {
        $user = User::factory()->create();
        $recipe = $this->recipeWith([['name' => 'Soy sauce', 'quantity' => '1/2', 'unit' => 'cup'], ['name' => 'Cane vinegar', 'quantity' => '1/4', 'unit' => 'cup']]);

        $this->actingAs($user, 'sanctum')->postJson($this->listUrl($recipe), ['names' => ['Soy sauce', 'Cane vinegar'], 'swaps' => ['Soy sauce' => 'Tamari']])
            ->assertCreated()->assertJsonPath('added', 2);

        $names = ShoppingList::where('user_id', $user->id)->pluck('ingredient_name')->map(fn ($name) => strtolower($name))->all();
        $this->assertContains('tamari', $names);
        $this->assertContains('cane vinegar', $names);
        $this->assertNotContains('soy sauce', $names);
        $this->assertEquals(0.5, (float) ShoppingList::where('user_id', $user->id)->whereRaw('lower(ingredient_name) = ?', ['tamari'])->value('quantity'));
    }

    public function test_a_swap_already_in_the_pantry_is_not_added_and_the_cook_is_told(): void
    {
        $user = User::factory()->create();
        PantryItem::create(['user_id' => $user->id, 'name' => 'Coconut aminos', 'quantity' => '1', 'quantity_value' => 1, 'unit' => 'bottle', 'freshness_status' => 'fresh']);
        $recipe = $this->recipeWith([['name' => 'Soy sauce', 'quantity' => '1', 'unit' => 'cup']]);

        $this->actingAs($user, 'sanctum')->postJson($this->listUrl($recipe), ['names' => ['Soy sauce'], 'swaps' => ['Soy sauce' => 'coconut aminos']])
            ->assertCreated()->assertJsonPath('added', 0)->assertJsonFragment(['message' => 'Nothing was added. Coconut aminos is already in your pantry, so it was not added.']);
        $this->assertSame(0, ShoppingList::where('user_id', $user->id)->count());
    }

    public function test_a_vegan_still_sees_plant_milks_and_flax_egg_because_their_names_are_not_what_they_are_made_of(): void
    {
        $names = fn (string $ingredient, array $avoid) => array_column($this->names($ingredient, $avoid), 'name');

        $this->assertSame(['soy milk', 'oat milk', 'coconut milk'], $names('milk', ['vegan']));
        $this->assertSame(['oat milk', 'coconut milk'], $names('milk', ['vegan', 'soy']));           // what they ARE made of still counts
        $this->assertSame(['silken tofu', 'flax egg'], $names('egg', ['vegan']));
        $this->assertSame(['flax egg'], $names('egg', ['soy']));
        $this->assertSame(['evaporated milk'], array_values(array_diff($names('coconut milk', []), $names('coconut milk', ['vegan']))));
    }

    private function scheduledPlanFor(User $user, Recipe $recipe): array
    {
        return $this->actingAs($user, 'sanctum')->postJson('/api/meal-plans', [
            'recipe_id' => $recipe->id, 'planned_date' => today()->toDateString(), 'meal_type' => 'dinner', 'servings' => 2,
        ])->assertCreated()->json();
    }

    public function test_meal_shortages_use_the_chosen_swap_and_leave_out_one_that_is_already_in_the_pantry(): void
    {
        $user = User::factory()->create();
        PantryItem::create(['user_id' => $user->id, 'name' => 'Coconut aminos', 'quantity' => '1', 'quantity_value' => 1, 'unit' => 'bottle', 'freshness_status' => 'fresh']);
        $recipe = $this->recipeWith([['name' => 'Soy sauce', 'quantity' => '1', 'unit' => 'cup'], ['name' => 'Cane vinegar', 'quantity' => '1/4', 'unit' => 'cup']]);
        $plan = $this->scheduledPlanFor($user, $recipe);
        $url = "/api/meal-plans/{$plan['id']}/shopping-list";

        $this->actingAs($user, 'sanctum')->postJson($url, ['swaps' => ['Soy sauce' => 'coconut aminos']])
            ->assertCreated()->assertJsonCount(1, 'items')
            ->assertJsonFragment(['message' => 'Meal shortages were added to the shopping list. Coconut aminos is already in your pantry, so it was not added.']);
        $names = ShoppingList::where('user_id', $user->id)->pluck('ingredient_name')->map(fn ($name) => strtolower($name))->all();
        $this->assertSame(['cane vinegar'], $names);

        ShoppingList::query()->delete();
        $this->actingAs($user, 'sanctum')->postJson($url, ['swaps' => ['Soy sauce' => 'tamari']])->assertCreated()->assertJsonCount(2, 'items');
        $names = ShoppingList::where('user_id', $user->id)->pluck('ingredient_name')->map(fn ($name) => strtolower($name))->sort()->values()->all();
        $this->assertSame(['cane vinegar', 'tamari'], $names);

        // Without swaps it behaves exactly as before, and a swap that is not offered is refused.
        ShoppingList::query()->delete();
        $this->actingAs($user, 'sanctum')->postJson($url)->assertCreated()->assertJsonCount(2, 'items');
        $this->actingAs($user, 'sanctum')->postJson($url, ['swaps' => ['Soy sauce' => 'peanut butter']])->assertStatus(422);
    }

    public function test_the_server_refuses_a_swap_it_would_not_offer_for_this_cook(): void
    {
        $user = User::factory()->create();
        Profile::forceCreate(['user_id' => $user->id, 'allergies' => ['soy']]);
        $recipe = $this->recipeWith([['name' => 'Soy sauce', 'quantity' => '1', 'unit' => 'cup']]);

        // Tamari is soy: refused even though the app never offers it. So is something that is not a swap at all.
        $this->actingAs($user, 'sanctum')->postJson($this->listUrl($recipe), ['names' => ['Soy sauce'], 'swaps' => ['Soy sauce' => 'tamari']])->assertStatus(422);
        $this->actingAs($user, 'sanctum')->postJson($this->listUrl($recipe), ['names' => ['Soy sauce'], 'swaps' => ['Soy sauce' => 'peanut butter']])->assertStatus(422);
        $this->assertSame(0, ShoppingList::where('user_id', $user->id)->count());
    }
}
