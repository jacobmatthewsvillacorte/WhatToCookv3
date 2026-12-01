<?php

namespace Tests\Feature;

use App\Models\PantryItem;
use App\Models\Recipe;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MealInsightsApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_recommendations_carry_health_tags_and_use_it_up_items(): void
    {
        $user = User::factory()->create();
        PantryItem::create(['user_id' => $user->id, 'name' => 'spinach', 'quantity' => '1', 'quantity_value' => 1, 'unit' => 'bunch',
            'freshness_status' => 'fresh', 'expiry_date' => now()->addDay()->toDateString()]);
        PantryItem::create(['user_id' => $user->id, 'name' => 'rice', 'quantity' => '1', 'quantity_value' => 1, 'unit' => 'kg',
            'freshness_status' => 'fresh', 'expiry_date' => now()->addMonths(6)->toDateString()]);
        $recipe = Recipe::create(['name' => 'Ginisang Monggo', 'instructions' => 'Cook.', 'servings' => 4, 'prep_time' => 10, 'cook_time' => 20,
            'calories' => 260, 'protein' => 16, 'carbs' => 30, 'fat' => 8]);
        $recipe->ingredients()->createMany([
            ['name' => 'mung beans', 'quantity' => '1', 'unit' => 'cup'],
            ['name' => 'spinach', 'quantity' => '1', 'unit' => 'bunch'],
        ]);

        $this->actingAs($user, 'sanctum')->getJson('/api/recipes/recommendations')
            ->assertOk()
            ->assertJsonPath('expiring_items.0.name', 'spinach')
            ->assertJsonPath('expiring_items.0.days_left', 1)
            ->assertJsonCount(1, 'expiring_items')
            ->assertJsonPath('recommendations.0.recipe.id', $recipe->id)
            ->assertJsonPath('recommendations.0.uses_expiring', ['spinach'])
            ->assertJsonStructure(['recommendations' => [['match_percentage', 'health' => ['grade', 'score', 'reasons'], 'tags']]])
            ->assertJsonFragment(['tags' => ['quick', 'light', 'low_sugar', 'kid_friendly', 'use_it_up']]);
    }

    public function test_days_left_count_from_the_users_local_date_not_server_utc(): void
    {
        // 19:00 UTC on Nov 27 is already 03:00 on Nov 28 in Manila.
        $this->travelTo(\Carbon\Carbon::parse('2026-11-27 19:00:00', 'UTC'));
        $user = User::factory()->create();
        PantryItem::create(['user_id' => $user->id, 'name' => 'cabbage', 'quantity' => '1', 'quantity_value' => 1, 'unit' => 'head',
            'freshness_status' => 'fresh', 'expiry_date' => '2026-11-29']);

        $this->actingAs($user, 'sanctum')->getJson('/api/recipes/recommendations?today=2026-11-28')
            ->assertJsonPath('expiring_items.0.days_left', 1);
        // Without the device date the server's own day is used.
        $this->actingAs($user, 'sanctum')->getJson('/api/recipes/recommendations')
            ->assertJsonPath('expiring_items.0.days_left', 2);
        // A far-off client date is not trusted.
        $this->actingAs($user, 'sanctum')->getJson('/api/recipes/recommendations?today=2026-11-01')
            ->assertJsonPath('expiring_items.0.days_left', 2);
        $this->actingAs($user, 'sanctum')->getJson('/api/recipes/recommendations?today=28-11-2026')->assertStatus(422);
    }

    public function test_recipe_search_filters_by_craving_and_sorts_healthiest_before_paginating(): void
    {
        $user = User::factory()->create();
        $make = function (string $name, array $nutrition, array $ingredients, int $minutes) {
            $recipe = Recipe::create(['name' => $name, 'instructions' => 'Cook.', 'servings' => 4, 'prep_time' => $minutes, 'cook_time' => 0, ...$nutrition]);
            $recipe->ingredients()->createMany(array_map(fn ($n) => ['name' => $n, 'quantity' => '1', 'unit' => 'pc'], $ingredients));
        };
        $make('Adobo', ['calories' => 640, 'protein' => 43, 'carbs' => 3, 'fat' => 41], ['chicken', 'soy sauce'], 50);
        $make('Chopsuey', ['calories' => 220, 'protein' => 14, 'carbs' => 16, 'fat' => 10], ['cabbage', 'carrot', 'broccoli'], 25);
        $make('Pancit', ['calories' => 300, 'protein' => 15, 'carbs' => 45, 'fat' => 8], ['noodles', 'cabbage'], 30);

        $this->actingAs($user, 'sanctum')->getJson('/api/recipes?include_match=1&sort=healthiest&per_page=2')
            ->assertOk()
            ->assertJsonPath('total', 3)
            ->assertJsonPath('data.0.recipe.name', 'Chopsuey')
            ->assertJsonPath('data.1.recipe.name', 'Pancit');
        $this->actingAs($user, 'sanctum')->getJson('/api/recipes?include_match=1&sort=healthiest&per_page=2&page=2')
            ->assertJsonPath('data.0.recipe.name', 'Adobo');

        $quick = $this->actingAs($user, 'sanctum')->getJson('/api/recipes?include_match=1&craving=quick')->assertOk();
        $this->assertSame(['Chopsuey', 'Pancit'], array_column(array_column($quick->json('data'), 'recipe'), 'name'));

        $this->actingAs($user, 'sanctum')->getJson('/api/recipes?craving=spicy')->assertStatus(422);

        // "Almost there": missing only 1-2 ingredients. Chopsuey needs cabbage, carrot, broccoli; the user has cabbage.
        PantryItem::create(['user_id' => $user->id, 'name' => 'cabbage', 'quantity' => '5', 'quantity_value' => 5, 'unit' => 'pc', 'freshness_status' => 'fresh']);
        $almost = $this->actingAs($user, 'sanctum')->getJson('/api/recipes?include_match=1&craving=almost')->assertOk();
        $this->assertSame(['Adobo', 'Chopsuey', 'Pancit'], array_column(array_column($almost->json('data'), 'recipe'), 'name'));
        $this->assertTrue(collect($almost->json('data'))->every(fn ($card) => count($card['missing_ingredients']) >= 1 && count($card['missing_ingredients']) <= 2));
    }

    public function test_recipe_detail_includes_health_breakdown_without_dropping_fields(): void
    {
        $user = User::factory()->create();
        $recipe = Recipe::create(['name' => 'Chopsuey', 'instructions' => 'Cook.', 'servings' => 4, 'calories' => 220, 'protein' => 14, 'carbs' => 16, 'fat' => 10]);
        $recipe->ingredients()->createMany([
            ['name' => 'cabbage', 'quantity' => '1', 'unit' => 'head'],
            ['name' => 'carrot', 'quantity' => '1', 'unit' => 'pc'],
        ]);

        $this->actingAs($user, 'sanctum')->getJson("/api/recipes/{$recipe->id}")
            ->assertOk()
            ->assertJsonPath('name', 'Chopsuey')
            ->assertJsonCount(2, 'ingredients')
            ->assertJsonStructure(['id', 'name', 'image_url', 'ingredients', 'health' => ['grade', 'score', 'reasons' => [['text', 'positive']]], 'tags']);
    }

    public function test_recipe_cards_stay_small_and_leave_out_the_steps_and_duplicate_ingredient_lists(): void
    {
        $user = User::factory()->create();
        $recipe = Recipe::create(['name' => 'Tinola', 'instructions' => 'Long steps...', 'cooking_tips' => 'A tip', 'servings' => 4, 'prep_time' => 10, 'cook_time' => 20]);
        $recipe->ingredients()->create(['name' => 'chicken', 'quantity' => '500', 'unit' => 'g']);

        foreach (['/api/recipes/recommendations' => 'recommendations', '/api/recipes?include_match=1' => 'data'] as $url => $key) {
            $card = $this->actingAs($user, 'sanctum')->getJson($url)->assertOk()->json($key.'.0');

            $this->assertArrayNotHasKey('instructions', $card['recipe']);
            $this->assertArrayNotHasKey('cooking_tips', $card['recipe']);
            $this->assertArrayNotHasKey('ingredients', $card['recipe']);
            $this->assertArrayNotHasKey('ingredients', $card);
            $this->assertSame('chicken', $card['missing_ingredients'][0]['name']);   // still sent once, for the card's shopping hint
            $this->assertSame('Tinola', $card['recipe']['name']);
        }
    }
}
