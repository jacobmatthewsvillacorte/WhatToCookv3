<?php

namespace Tests\Feature;

use App\Models\MealPlan;
use App\Models\PantryItem;
use App\Models\Recipe;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Pantry staples ("always have"): in stock for matching, never a shortage, never deducted. */
class PantryStaplesApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_staple_covers_the_recipe_and_is_not_deducted_when_cooking(): void
    {
        $user = User::factory()->create();
        $recipe = Recipe::create(['name' => 'Adobo', 'instructions' => 'Cook.', 'servings' => 2, 'created_by' => $user->id]);
        $recipe->ingredients()->createMany([
            ['name' => 'Chicken', 'quantity' => '1', 'unit' => 'kg'],
            ['name' => 'Soy sauce', 'quantity' => '120', 'unit' => 'ml'],
            ['name' => 'Salt', 'quantity' => null, 'unit' => null], // "to taste"
        ]);
        $chicken = PantryItem::create(['user_id' => $user->id, 'name' => 'Chicken', 'quantity' => '2', 'quantity_value' => 2, 'unit' => 'kg', 'freshness_status' => 'fresh']);
        // Only a splash of soy sauce left, but it is a staple: still counts as available.
        $soy = PantryItem::create(['user_id' => $user->id, 'name' => 'Soy sauce', 'quantity' => '10', 'quantity_value' => 10, 'unit' => 'ml', 'freshness_status' => 'fresh', 'is_staple' => true]);
        $salt = PantryItem::create(['user_id' => $user->id, 'name' => 'Salt', 'quantity' => '1', 'quantity_value' => 1, 'unit' => 'pack', 'freshness_status' => 'fresh', 'is_staple' => true]);

        $this->actingAs($user, 'sanctum')->getJson("/api/recipes/{$recipe->id}/match")
            ->assertOk()
            ->assertJsonPath('match_percentage', 100)
            ->assertJsonCount(0, 'missing_ingredients')
            ->assertJsonCount(0, 'needs_review_ingredients');

        $plan = MealPlan::create(['user_id' => $user->id, 'recipe_id' => $recipe->id, 'planned_date' => '2026-08-03', 'meal_type' => 'dinner', 'servings' => 2]);
        $this->actingAs($user, 'sanctum')->getJson("/api/meal-plans/{$plan->id}/preflight")
            ->assertOk()
            ->assertJsonPath('can_cook_from_pantry', true);

        $this->actingAs($user, 'sanctum')->postJson("/api/meal-plans/{$plan->id}/complete")->assertOk();

        $this->assertDatabaseHas('pantry_items', ['id' => $chicken->id, 'quantity_value' => 1]);  // deducted
        $this->assertDatabaseHas('pantry_items', ['id' => $soy->id, 'quantity_value' => 10]);     // staple untouched
        $this->assertDatabaseHas('pantry_items', ['id' => $salt->id, 'quantity_value' => 1]);
    }

    public function test_a_staple_only_covers_the_same_ingredient_not_word_overlaps(): void
    {
        $user = User::factory()->create();
        $recipe = Recipe::create(['name' => 'Fish stew', 'instructions' => 'Cook.', 'servings' => 2, 'created_by' => $user->id]);
        $recipe->ingredients()->createMany([
            ['name' => 'fresh fish', 'quantity' => '500', 'unit' => 'g'],
            // More than the 1+1 tbsp of soy/fish sauce the (pre-existing) loose name matcher pools for it:
            // only a staple's "always in stock" would cover this, and it must not.
            ['name' => 'oyster sauce', 'quantity' => '5', 'unit' => 'tbsp'],
            ['name' => 'minced garlic', 'quantity' => '3', 'unit' => 'cloves'],
            ['name' => 'bay leaves', 'quantity' => '2', 'unit' => 'pcs'],
        ]);
        foreach ([['fish sauce', 'tbsp'], ['soy sauce', 'tbsp'], ['garlic', 'cloves'], ['bay leaf', 'pcs']] as [$name, $unit]) {
            PantryItem::create(['user_id' => $user->id, 'name' => $name, 'quantity' => '1', 'quantity_value' => 1, 'unit' => $unit, 'freshness_status' => 'fresh', 'is_staple' => true]);
        }

        $match = $this->actingAs($user, 'sanctum')->getJson("/api/recipes/{$recipe->id}/match")->assertOk();
        $available = array_column($match->json('available_ingredients'), 'name');
        // (The general name matcher may still list these as "needs review"; they just aren't treated as in stock.)
        $this->assertNotContains('fresh fish', $available, 'a "fish sauce" staple must not cover fresh fish');
        $this->assertNotContains('oyster sauce', $available, 'a "soy sauce" staple must not cover oyster sauce');
        $this->assertContains('minced garlic', $available, '"garlic" staple covers minced garlic');
        $this->assertContains('bay leaves', $available, '"bay leaf" staple covers bay leaves');
    }

    public function test_a_large_staple_never_makes_a_different_ingredient_look_ready(): void
    {
        $user = User::factory()->create();
        $recipe = Recipe::create(['name' => 'Stir fry', 'instructions' => 'Cook.', 'servings' => 2, 'created_by' => $user->id]);
        $recipe->ingredients()->create(['name' => 'sesame oil', 'quantity' => '1', 'unit' => 'tbsp']);
        PantryItem::create(['user_id' => $user->id, 'name' => 'oil', 'quantity' => '1000', 'quantity_value' => 1000, 'unit' => 'ml', 'freshness_status' => 'fresh', 'is_staple' => true]);
        $plan = MealPlan::create(['user_id' => $user->id, 'recipe_id' => $recipe->id, 'planned_date' => '2026-08-03', 'meal_type' => 'dinner', 'servings' => 2]);

        // Preflight and cooking agree: sesame oil is missing (not "ready" and then "Not enough").
        $this->actingAs($user, 'sanctum')->getJson("/api/meal-plans/{$plan->id}/preflight")
            ->assertOk()
            ->assertJsonPath('can_cook_from_pantry', false)
            ->assertJsonPath('ingredients_by_status.missing.0.name', 'sesame oil');
    }

    public function test_the_edit_form_resending_an_estimated_date_does_not_keep_it_for_a_staple(): void
    {
        $user = User::factory()->create();
        \App\Models\IngredientCatalog::create(['canonical_name' => 'garlic', 'aliases' => ['bawang'], 'category' => 'produce', 'is_approved' => true, 'default_units' => ['cloves']]);
        $tomorrow = now()->addDay()->toDateString();
        $garlic = PantryItem::create(['user_id' => $user->id, 'name' => 'garlic', 'quantity' => '5', 'quantity_value' => 5, 'unit' => 'cloves',
            'freshness_status' => 'fresh', 'expiry_date' => $tomorrow, 'freshness_review_date' => $tomorrow, 'is_expiry_estimated' => true]);

        // The edit sheet sends the whole form, including the stored (estimated) dates.
        $this->actingAs($user, 'sanctum')->putJson("/api/pantry/{$garlic->id}", [
            'name' => 'garlic', 'quantity' => 5, 'unit' => 'cloves', 'is_staple' => true,
            'expiry_date' => $tomorrow, 'freshness_review_date' => $tomorrow,
        ])->assertOk();

        $garlic->refresh();
        $this->assertTrue($garlic->is_staple);
        $this->assertNull($garlic->expiry_date);

        // A date the user really typed is kept.
        $this->actingAs($user, 'sanctum')->putJson("/api/pantry/{$garlic->id}", ['expiry_date' => now()->addMonth()->toDateString()])->assertOk();
        $this->assertNotNull($garlic->fresh()->expiry_date);
    }

    public function test_staples_never_get_an_estimated_expiry(): void
    {
        $user = User::factory()->create();
        // Flagging an existing lot whose expiry was only estimated clears it.
        $garlic = PantryItem::create(['user_id' => $user->id, 'name' => 'garlic', 'quantity' => '5', 'quantity_value' => 5, 'unit' => 'cloves',
            'freshness_status' => 'review', 'expiry_date' => now()->addDay()->toDateString(), 'freshness_review_date' => now()->addDay()->toDateString(), 'is_expiry_estimated' => true]);

        $this->actingAs($user, 'sanctum')->putJson("/api/pantry/{$garlic->id}", ['is_staple' => true])->assertOk();

        $garlic->refresh();
        $this->assertTrue($garlic->is_staple);
        $this->assertNull($garlic->expiry_date);
        $this->assertNull($garlic->freshness_review_date);
        $this->assertSame('fresh', $garlic->freshness_status);

        // And it is not a "use it up" item.
        $this->actingAs($user, 'sanctum')->getJson('/api/recipes/recommendations')->assertJsonCount(0, 'expiring_items');
    }

    public function test_items_can_be_marked_as_staples_through_the_api(): void
    {
        $user = User::factory()->create();
        $item = PantryItem::create(['user_id' => $user->id, 'name' => 'Garlic', 'quantity' => '1', 'quantity_value' => 1, 'unit' => 'head', 'freshness_status' => 'fresh']);

        $this->actingAs($user, 'sanctum')->putJson("/api/pantry/{$item->id}", ['is_staple' => true])->assertOk();
        $this->assertTrue($item->fresh()->is_staple);

        $this->actingAs($user, 'sanctum')->putJson("/api/pantry/{$item->id}", ['is_staple' => 'yes'])->assertStatus(422);
    }

    public function test_a_different_kind_of_product_is_not_the_same_food(): void
    {
        $user = User::factory()->create();
        foreach ([["Fish sauce", "tbsp"], ["Garlic powder", "tsp"], ["Chicken bouillon", "pcs"], ["Soy sauce", "tbsp"]] as [$name, $unit]) {
            PantryItem::create(["user_id" => $user->id, "name" => $name, "quantity" => "5", "quantity_value" => 5, "unit" => $unit, "freshness_status" => "fresh"]);
        }
        $recipe = Recipe::create(["name" => "Test", "instructions" => "Cook.", "servings" => 2, "created_by" => $user->id]);
        $recipe->ingredients()->createMany([
            ["name" => "fish", "quantity" => "1", "unit" => "tbsp"],
            ["name" => "garlic", "quantity" => "1", "unit" => "tsp"],
            ["name" => "chicken", "quantity" => "1", "unit" => "pcs"],
            ["name" => "oyster sauce", "quantity" => "1", "unit" => "tbsp"],
            ["name" => "Kikkoman soy sauce", "quantity" => "1", "unit" => "tbsp"],
        ]);

        $match = $this->actingAs($user, "sanctum")->getJson("/api/recipes/{$recipe->id}/match")->assertOk();

        $available = array_column($match->json("available_ingredients"), "name");
        $this->assertSame(["Kikkoman soy sauce"], $available);                        // the same product still matches
        $this->assertEqualsCanonicalizing(["fish", "garlic", "chicken", "oyster sauce"], array_column($match->json("missing_ingredients"), "name"));
    }

    public function test_punctuation_and_equivalent_kinds_still_match_but_cut_meat_and_juice_are_the_food(): void
    {
        $user = User::factory()->create();
        foreach ([["Soy sauce, 1L", "ml"], ["Fish sauce/patis", "ml"], ["Chicken broth", "ml"], ["Beef", "kg"], ["Calamansi", "pcs"]] as [$name, $unit]) {
            PantryItem::create(["user_id" => $user->id, "name" => $name, "quantity" => "9", "quantity_value" => 9, "unit" => $unit, "freshness_status" => "fresh"]);
        }
        $recipe = Recipe::create(["name" => "Test 2", "instructions" => "Cook.", "servings" => 2, "created_by" => $user->id]);
        $recipe->ingredients()->createMany([
            ["name" => "soy sauce", "quantity" => "1", "unit" => "ml"],
            ["name" => "fish sauce", "quantity" => "1", "unit" => "ml"],
            ["name" => "chicken stock", "quantity" => "1", "unit" => "ml"],
            ["name" => "beef cubes", "quantity" => "1", "unit" => "kg"],
            ["name" => "calamansi juice", "quantity" => "1", "unit" => "pcs"],
        ]);

        $match = $this->actingAs($user, "sanctum")->getJson("/api/recipes/{$recipe->id}/match")->assertOk();

        $this->assertEqualsCanonicalizing(["soy sauce", "fish sauce", "chicken stock", "beef cubes", "calamansi juice"], array_column($match->json("available_ingredients"), "name"));
    }
}
