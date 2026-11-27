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

    public function test_items_can_be_marked_as_staples_through_the_api(): void
    {
        $user = User::factory()->create();
        $item = PantryItem::create(['user_id' => $user->id, 'name' => 'Garlic', 'quantity' => '1', 'quantity_value' => 1, 'unit' => 'head', 'freshness_status' => 'fresh']);

        $this->actingAs($user, 'sanctum')->putJson("/api/pantry/{$item->id}", ['is_staple' => true])->assertOk();
        $this->assertTrue($item->fresh()->is_staple);

        $this->actingAs($user, 'sanctum')->putJson("/api/pantry/{$item->id}", ['is_staple' => 'yes'])->assertStatus(422);
    }
}
