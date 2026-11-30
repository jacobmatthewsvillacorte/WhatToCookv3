<?php

namespace Tests\Feature;

use App\Models\Ingredient;
use App\Models\IngredientCatalog;
use App\Models\NutritionFood;
use App\Models\Recipe;
use App\Models\User;
use App\Services\RecipeCompleteness;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AdminRecipeQualityTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();

        return $admin;
    }

    private function food(int $fdc = 100, array $overrides = []): NutritionFood
    {
        return NutritionFood::create($overrides + [
            'fdc_id' => $fdc,
            'description' => "Food {$fdc}",
            'normalized_name' => "food-{$fdc}",
            'source' => 'usda',
            'nutrients' => ['calories' => 200, 'protein' => 20, 'carbs' => 10, 'fat' => 5, 'fiber' => 1, 'sodium' => 50, 'sugar' => 2,
                'available_nutrients' => ['calories', 'protein', 'carbs', 'fat', 'fiber', 'sodium', 'sugar']],
        ]);
    }

    private function recipe(string $name, array $attrs = [], array $ingredients = []): Recipe
    {
        $recipe = Recipe::create($attrs + ['name' => $name, 'instructions' => '1. Cook.', 'servings' => 2]);
        foreach ($ingredients as $ingredient) {
            $recipe->ingredients()->create($ingredient);
        }

        return $recipe;
    }

    private function approve(string $name): void
    {
        IngredientCatalog::updateOrCreate(['canonical_name' => $name], ['aliases' => [], 'category' => 'test', 'is_approved' => true, 'default_units' => ['g']]);
    }

    public function test_list_flags_each_kind_of_gap_and_filters_by_it(): void
    {
        $food = $this->food();
        $this->recipe('Complete Dish', ['image' => 'recipes/a.jpg', 'description' => 'Nice', 'prep_time' => 5],
            [['name' => 'rice', 'quantity' => '500', 'unit' => 'g', 'nutrition_food_id' => $food->id]]);
        $this->recipe('No Photo Dish', ['description' => 'Nice', 'prep_time' => 5],
            [['name' => 'rice', 'quantity' => '500', 'unit' => 'g', 'nutrition_food_id' => $food->id]]);
        $this->recipe('Unlinked Dish', ['image' => 'recipes/b.jpg', 'description' => 'Nice', 'cook_time' => 5],
            [['name' => 'rice', 'quantity' => '500', 'unit' => 'g']]);
        $this->recipe('Bare Dish');

        $this->actingAs($this->admin());

        $this->get('/admin/recipes')->assertOk()
            ->assertSee('1 of 4')
            ->assertSee('USDA not connected');

        $this->get('/admin/recipes?filter=photo')
            ->assertSee('No Photo Dish')->assertSee('Bare Dish')
            ->assertDontSee('Complete Dish')->assertDontSee('Unlinked Dish');

        $this->get('/admin/recipes?filter=nutrition')
            ->assertSee('Unlinked Dish')->assertSee('Bare Dish')
            ->assertDontSee('Complete Dish')->assertDontSee('No Photo Dish');

        $this->get('/admin/recipes?filter=description')
            ->assertSee('Bare Dish')->assertDontSee('Complete Dish');

        $this->get('/admin/recipes?filter=ready')
            ->assertSee('Complete Dish')->assertDontSee('Bare Dish');
    }

    public function test_filter_search_and_page_work_together(): void
    {
        for ($i = 1; $i <= 20; $i++) {
            $this->recipe(sprintf('Soup %02d', $i));
        }
        $this->recipe('Stew Only');
        $this->actingAs($this->admin());

        $page2 = $this->get('/admin/recipes?filter=photo&q=Soup&page=2')->assertOk();
        $page2->assertSee('Soup 16')->assertSee('Soup 20')->assertDontSee('Soup 01')->assertDontSee('Stew Only');
        $page2->assertSee('Page 2 of 2');
        $page2->assertSee('filter=photo', false);
    }

    public function test_index_query_count_does_not_grow_with_the_number_of_recipes(): void
    {
        $food = $this->food();
        $make = fn (int $n) => collect(range(1, $n))->each(fn ($i) => $this->recipe("R{$n}-{$i}", [], [
            ['name' => 'rice', 'quantity' => '1', 'unit' => 'kg', 'nutrition_food_id' => $food->id],
            ['name' => 'salt', 'quantity' => '1', 'unit' => 'tsp'],
        ]));
        $this->actingAs($this->admin());

        $make(2);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get('/admin/recipes')->assertOk();
        $small = count(DB::getQueryLog());

        $make(10);
        DB::flushQueryLog();
        $this->get('/admin/recipes')->assertOk();
        $large = count(DB::getQueryLog());

        $this->assertSame($small, $large, 'The recipe list must not run extra queries per recipe.');
    }

    public function test_alternative_ingredients_do_not_change_totals_or_completeness(): void
    {
        $food = $this->food();
        $recipe = $this->recipe('With Alternative', ['image' => 'recipes/a.jpg', 'description' => 'x', 'prep_time' => 1, 'servings' => 1], [
            ['name' => 'rice', 'quantity' => '100', 'unit' => 'g', 'nutrition_food_id' => $food->id],
            ['name' => 'tofu', 'quantity' => '100', 'unit' => 'g', 'is_substitute' => true],
        ]);

        $report = app(RecipeCompleteness::class)->assess($recipe->fresh());

        $this->assertTrue($report['ready']);
        $this->assertSame(1, $report['nutrition']['total']);
        $this->assertEquals(200, $report['nutrition']['per_serving']['calories']);
    }

    public function test_a_recipe_without_ingredients_is_never_ready(): void
    {
        $recipe = $this->recipe('Empty', ['image' => 'recipes/a.jpg', 'description' => 'x', 'prep_time' => 1]);

        $this->assertFalse(app(RecipeCompleteness::class)->assess($recipe)['ready']);
    }

    public function test_a_plain_weight_quantity_needs_no_separate_grams_but_a_cup_does(): void
    {
        $this->approve('rice');
        $this->food(555);
        $this->actingAs($this->admin());
        Http::fake();

        $base = ['name' => 'Weight Test', 'instructions' => 'Cook.', 'servings' => 2];

        $this->post('/admin/recipes', $base + ['ingredients' => [['name' => 'rice', 'quantity' => '2', 'unit' => 'kg', 'nutrition_fdc_id' => 555]]])
            ->assertSessionHasNoErrors();
        $this->assertSame(1, Recipe::where('name', 'Weight Test')->count());
        // 2 kg of a 200 kcal/100 g food, 2 servings = 2000 kcal each, computed on the server.
        $this->assertEquals(2000, Recipe::where('name', 'Weight Test')->first()->calories);

        $this->post('/admin/recipes', ['name' => 'Cup Test'] + $base + ['ingredients' => [['name' => 'rice', 'quantity' => '2', 'unit' => 'cup', 'nutrition_fdc_id' => 555]]])
            ->assertSessionHasErrors('ingredients.0.nutrition_grams');
        $this->assertSame(0, Recipe::where('name', 'Cup Test')->count());

        // The form must re-render (not crash) with the connected USDA food restored and the reason shown.
        $this->followingRedirects()->from('/admin/recipes/create')
            ->post('/admin/recipes', ['name' => 'Cup Again'] + $base + ['ingredients' => [['name' => 'rice', 'quantity' => '2', 'unit' => 'cup', 'nutrition_fdc_id' => 555]]])
            ->assertOk()
            ->assertSee('Enter the ingredient weight in grams')
            ->assertSee('Food 555');

        // Reusing the cached USDA food means saving never needs the live API.
        Http::assertNothingSent();
    }

    public function test_editing_a_recipe_keeps_an_external_photo(): void
    {
        $this->approve('rice');
        $recipe = $this->recipe('Seeded Photo', ['image' => 'https://example.test/photo.jpg'], [['name' => 'rice', 'quantity' => '1', 'unit' => 'kg']]);
        $this->actingAs($this->admin());

        $this->put("/admin/recipes/{$recipe->id}", ['name' => 'Seeded Photo', 'instructions' => 'Cook.', 'ingredients' => [['name' => 'rice', 'quantity' => '1', 'unit' => 'kg']]])
            ->assertSessionHasNoErrors();

        $this->assertSame('https://example.test/photo.jpg', $recipe->fresh()->image);
    }

    public function test_suggestions_prefer_a_food_already_used_in_other_recipes_and_save_nothing(): void
    {
        $this->approve('rice');
        $food = $this->food(321);
        $this->recipe('Uses Rice A', [], [['name' => 'rice', 'quantity' => '1', 'unit' => 'kg', 'nutrition_food_id' => $food->id]]);
        $this->recipe('Uses Rice B', [], [['name' => 'rice', 'quantity' => '1', 'unit' => 'kg', 'nutrition_food_id' => $food->id]]);
        $this->actingAs($this->admin());
        Http::fake();

        $response = $this->getJson('/admin/nutrition/suggest?names[]=rice')->assertOk();

        $response->assertJsonPath('suggestions.rice.source', 'other_recipes')
            ->assertJsonPath('suggestions.rice.fdc_id', 321)
            ->assertJsonPath('suggestions.rice.uses', 2);
        Http::assertNothingSent();
        $this->assertSame(1, NutritionFood::count());
        $this->assertSame(2, Ingredient::whereNotNull('nutrition_food_id')->count());
    }

    public function test_usda_suggestions_are_limited_to_generic_foods_and_never_saved(): void
    {
        config(['services.usda.key' => 'test-key']);
        Http::fake(['*foods/search*' => Http::response(['foods' => [
            ['fdcId' => 9001, 'description' => 'Garlic, raw', 'dataType' => 'SR Legacy', 'foodNutrients' => []],
        ]])]);
        $this->actingAs($this->admin());

        $this->getJson('/admin/nutrition/suggest?names[]=garlic')->assertOk()
            ->assertJsonPath('suggestions.garlic.source', 'usda')
            ->assertJsonPath('suggestions.garlic.fdc_id', 9001);

        Http::assertSent(fn ($request) => str_contains($request->url(), 'dataType=Foundation%2CSR%20Legacy') || str_contains($request->url(), 'dataType=Foundation,SR'));
        $this->assertSame(0, NutritionFood::count());
    }

    public function test_suggestions_without_a_usda_key_or_during_an_outage_return_nothing_instead_of_failing(): void
    {
        $this->actingAs($this->admin());
        Http::fake();

        $this->getJson('/admin/nutrition/suggest?names[]=garlic')->assertOk()->assertJson(['suggestions' => []]);

        config(['services.usda.key' => 'test-key']);
        Http::fake(['*' => Http::response('down', 500)]);
        $this->getJson('/admin/nutrition/suggest?names[]=onion')->assertOk()->assertJson(['suggestions' => []]);
    }

    public function test_edit_page_shows_saved_nutrition_and_what_is_missing(): void
    {
        $food = $this->food();
        $recipe = $this->recipe('Half Done', ['servings' => 1], [
            ['name' => 'rice', 'quantity' => '100', 'unit' => 'g', 'nutrition_food_id' => $food->id],
            ['name' => 'salt', 'quantity' => '1', 'unit' => 'tsp'],
        ]);
        $this->actingAs($this->admin());

        $this->get("/admin/recipes/{$recipe->id}/edit")->assertOk()
            ->assertSee('Saved nutrition per serving')
            ->assertSee('1 of 2 ingredients are connected')
            ->assertSee('No photo yet')
            ->assertSee('1 of 2 ingredients not linked to USDA');
    }

    public function test_recalculate_command_refreshes_linked_recipes_and_leaves_hand_entered_ones_alone(): void
    {
        $food = $this->food();
        $linked = $this->recipe('Linked', ['servings' => 1, 'calories' => 999], [['name' => 'rice', 'quantity' => '100', 'unit' => 'g', 'nutrition_food_id' => $food->id]]);
        $manual = $this->recipe('Manual', ['servings' => 1, 'calories' => 450], [['name' => 'rice', 'quantity' => '100', 'unit' => 'g']]);

        $this->artisan('recipes:recalculate-nutrition', ['--dry-run' => true])->assertSuccessful();
        $this->assertEquals(999, $linked->fresh()->calories);

        $this->artisan('recipes:recalculate-nutrition')->assertSuccessful();
        $this->assertEquals(200, $linked->fresh()->calories);
        $this->assertEquals(450, $manual->fresh()->calories);
    }

    public function test_an_outside_photo_link_is_kept_but_does_not_count_as_a_photo(): void
    {
        $recipe = $this->recipe('Link Only', ['image' => 'https://example.test/photo.jpg', 'description' => 'x', 'prep_time' => 1]);

        $report = app(RecipeCompleteness::class)->assess($recipe);

        $this->assertContains('photo', $report['missing']);
        $this->assertStringContainsString('outside link', $report['checks']['photo']['detail']);
    }

    public function test_zero_and_negative_weight_quantities_are_not_weights(): void
    {
        $service = app(\App\Services\RecipeNutritionService::class);

        $this->assertNull($service->gramsFromQuantity('0', 'g'));
        $this->assertNull($service->gramsFromQuantity('-500', 'g'));
        $this->assertEquals(1500, $service->gramsFromQuantity('1 1/2', 'kg'));
    }

    public function test_an_old_usda_cache_without_coverage_info_is_refreshed_on_save(): void
    {
        config(['services.usda.key' => 'test-key']);
        $this->approve('rice');
        NutritionFood::create(['fdc_id' => 777, 'description' => 'Old', 'normalized_name' => 'old', 'source' => 'usda', 'nutrients' => ['calories' => 100]]);
        Http::fake(['*food/777*' => Http::response(['description' => 'Fresh', 'foodNutrients' => []])]);
        $this->actingAs($this->admin());

        $this->post('/admin/recipes', ['name' => 'Refresh Test', 'instructions' => 'Cook.', 'ingredients' => [['name' => 'rice', 'quantity' => '1', 'unit' => 'kg', 'nutrition_fdc_id' => 777]]])
            ->assertSessionHasNoErrors();

        Http::assertSentCount(1);
        $this->assertSame('Fresh', NutritionFood::where('fdc_id', 777)->first()->description);
    }

    public function test_recalculate_ignores_recipes_whose_only_link_is_an_alternative(): void
    {
        $food = $this->food();
        $recipe = $this->recipe('Alt Only', ['servings' => 1, 'calories' => 450], [
            ['name' => 'rice', 'quantity' => '100', 'unit' => 'g'],
            ['name' => 'tofu', 'quantity' => '100', 'unit' => 'g', 'is_substitute' => true, 'nutrition_food_id' => $food->id],
        ]);

        $this->artisan('recipes:recalculate-nutrition')->assertSuccessful();

        $this->assertEquals(450, $recipe->fresh()->calories);
    }

    public function test_suggest_skips_one_character_names_instead_of_failing(): void
    {
        $this->actingAs($this->admin());
        Http::fake();

        $this->getJson('/admin/nutrition/suggest?names[]=a&names[]=')->assertOk()->assertJson(['suggestions' => []]);
        Http::assertNothingSent();
    }

    public function test_list_shows_hand_entered_calories_for_unlinked_recipes_and_marks_partial_ones_approximate(): void
    {
        $food = $this->food();
        $this->recipe('Hand Entered', ['calories' => 333], [['name' => 'rice', 'quantity' => '1', 'unit' => 'cup']]);
        $this->recipe('Partly Linked', ['servings' => 1, 'calories' => 200], [
            ['name' => 'rice', 'quantity' => '100', 'unit' => 'g', 'nutrition_food_id' => $food->id],
            ['name' => 'salt', 'quantity' => '1', 'unit' => 'tsp'],
        ]);
        $this->actingAs($this->admin());

        $this->get('/admin/recipes')->assertSee('333 kcal')->assertSee('entered by hand')->assertSee('approximate');
    }

    public function test_saving_a_recipe_with_no_usda_link_keeps_its_hand_entered_calories(): void
    {
        $this->approve('rice');
        $recipe = $this->recipe('Hand Calories', ['calories' => 410, 'protein' => 20], [['name' => 'rice', 'quantity' => '1', 'unit' => 'cup']]);
        $this->actingAs($this->admin());

        $this->put("/admin/recipes/{$recipe->id}", ['name' => 'Hand Calories', 'instructions' => 'Cook.', 'ingredients' => [['name' => 'rice', 'quantity' => '2', 'unit' => 'cup']]])
            ->assertSessionHasNoErrors();

        $this->assertEquals(410, $recipe->fresh()->calories);
        $this->assertEquals(20, $recipe->fresh()->protein);
    }

    public function test_a_partly_connected_recipe_stores_no_macros_so_the_app_never_grades_a_partial_sum(): void
    {
        $this->approve('rice');
        $this->approve('salt');
        $this->food(555);
        $this->actingAs($this->admin());

        $this->post('/admin/recipes', ['name' => 'Half Connected', 'instructions' => 'Cook.', 'ingredients' => [
            ['name' => 'rice', 'quantity' => '100', 'unit' => 'g', 'nutrition_fdc_id' => 555],
            ['name' => 'salt', 'quantity' => '1', 'unit' => 'tsp'],
        ]])->assertSessionHasNoErrors();

        $recipe = Recipe::where('name', 'Half Connected')->firstOrFail();
        $this->assertNull($recipe->calories);
        $this->assertNull($recipe->protein);

        // Connect the second ingredient and give it a weight: now every ingredient counts and the macros are stored.
        $this->put("/admin/recipes/{$recipe->id}", ['name' => 'Half Connected', 'instructions' => 'Cook.', 'servings' => 1, 'ingredients' => [
            ['name' => 'rice', 'quantity' => '100', 'unit' => 'g', 'nutrition_fdc_id' => 555],
            ['name' => 'salt', 'quantity' => '10', 'unit' => 'g', 'nutrition_fdc_id' => 555],
        ]])->assertSessionHasNoErrors();

        $this->assertEquals(220, $recipe->fresh()->calories);
    }

    public function test_unknown_nutrients_name_the_nutrient_and_the_ingredient(): void
    {
        $partial = $this->food(900, ['nutrients' => ['calories' => 100, 'protein' => 1, 'carbs' => 10, 'fat' => 1, 'available_nutrients' => ['calories', 'protein', 'carbs', 'fat']]]);
        $recipe = $this->recipe('Missing Fiber', ['servings' => 1], [['name' => 'potatoes', 'quantity' => '100', 'unit' => 'g', 'nutrition_food_id' => $partial->id]]);
        $this->actingAs($this->admin());

        $report = app(RecipeCompleteness::class)->assess($recipe);
        $this->assertStringContainsString('fiber (potatoes)', $report['checks']['nutrition']['detail']);

        $this->get('/admin/recipes')->assertSee('All connected, some nutrients unknown');
    }

    private function usdaFood(int $fdc, string $name, bool $complete): array
    {
        $nutrients = [['nutrientId' => 1008, 'value' => 50], ['nutrientId' => 1003, 'value' => 1], ['nutrientId' => 1005, 'value' => 10], ['nutrientId' => 1004, 'value' => 0.5]];
        if ($complete) {
            $nutrients = array_merge($nutrients, [['nutrientId' => 1079, 'value' => 2], ['nutrientId' => 1093, 'value' => 5], ['nutrientId' => 2000, 'value' => 3]]);
        }

        return ['fdcId' => $fdc, 'description' => $name, 'dataType' => 'SR Legacy', 'foodNutrients' => $nutrients];
    }

    public function test_usda_suggestion_skips_records_with_gaps_and_takes_the_first_complete_one(): void
    {
        config(['services.usda.key' => 'test-key']);
        Http::fake(['*foods/search*' => Http::response(['foods' => [
            $this->usdaFood(1, 'Potatoes, branded, gaps', false),
            $this->usdaFood(2, 'Potatoes, raw', true),
            $this->usdaFood(3, 'Potatoes, boiled', true),
        ]])]);
        $this->actingAs($this->admin());

        $this->getJson('/admin/nutrition/suggest?names[]=potatoes')->assertOk()
            ->assertJsonPath('suggestions.potatoes.fdc_id', 2)
            ->assertJsonPath('suggestions.potatoes.complete', true)
            ->assertJsonPath('suggestions.potatoes.replaces', false);
    }

    public function test_a_connected_food_with_gaps_is_only_replaced_by_a_complete_record_never_by_itself(): void
    {
        config(['services.usda.key' => 'test-key']);
        Http::fake(['*foods/search*' => Http::response(['foods' => [
            $this->usdaFood(10, 'Carrots, current (gaps)', false),
            $this->usdaFood(11, 'Carrots, other (gaps)', false),
            $this->usdaFood(12, 'Carrots, raw', true),
        ]])]);
        $this->actingAs($this->admin());

        $this->getJson('/admin/nutrition/suggest?names[]=carrots&current[carrots]=10')->assertOk()
            ->assertJsonPath('suggestions.carrots.fdc_id', 12)
            ->assertJsonPath('suggestions.carrots.replaces', true);

        // Nothing complete on offer: a connected row gets no suggestion rather than a sideways move.
        Http::fake(['*foods/search*' => Http::response(['foods' => [$this->usdaFood(10, 'Carrots, current', false), $this->usdaFood(11, 'Carrots, other', false)]])]);
        $this->getJson('/admin/nutrition/suggest?names[]=onions&current[onions]=10')->assertOk()->assertJson(['suggestions' => []]);
    }

    public function test_other_recipe_suggestions_prefer_a_complete_food_and_never_repeat_the_current_one(): void
    {
        $this->approve('rice');
        $gappy = $this->food(701, ['nutrients' => ['calories' => 100, 'protein' => 1, 'carbs' => 1, 'fat' => 1, 'available_nutrients' => ['calories', 'protein', 'carbs', 'fat']]]);
        $full = $this->food(702);
        foreach (['A', 'B', 'C'] as $n) {
            $this->recipe("Gappy {$n}", [], [['name' => 'rice', 'quantity' => '1', 'unit' => 'kg', 'nutrition_food_id' => $gappy->id]]);
        }
        $this->recipe('Full A', [], [['name' => 'rice', 'quantity' => '1', 'unit' => 'kg', 'nutrition_food_id' => $full->id]]);
        $this->actingAs($this->admin());
        Http::fake();

        // The gappy food is used more often, but the complete one wins.
        $this->getJson('/admin/nutrition/suggest?names[]=rice')->assertOk()
            ->assertJsonPath('suggestions.rice.fdc_id', 702)->assertJsonPath('suggestions.rice.complete', true);

        // A row already on the complete food gets no sideways suggestion.
        $this->getJson('/admin/nutrition/suggest?names[]=rice&current[rice]=702')->assertOk()->assertJson(['suggestions' => []]);
        Http::assertNothingSent();
    }

    private function kcalFood(int $fdc, string $name, float $kcal): NutritionFood
    {
        return $this->food($fdc, ['description' => $name, 'nutrients' => ['calories' => $kcal, 'protein' => 1, 'carbs' => 1, 'fat' => 1, 'fiber' => 0, 'sodium' => 0, 'sugar' => 0,
            'available_nutrients' => ['calories', 'protein', 'carbs', 'fat', 'fiber', 'sodium', 'sugar']]]);
    }

    public function test_breakdown_flags_a_skin_only_chicken_and_an_impossible_pepper(): void
    {
        $skin = $this->kcalFood(1, 'Chicken, skin (drumsticks and thighs), raw', 440);
        $dressing = $this->kcalFood(2, 'Salad dressing, peppercorn dressing', 2360);
        $soy = $this->kcalFood(3, 'Soy sauce', 53);
        $recipe = $this->recipe('Wrong Matches', ['servings' => 4], [
            ['name' => 'chicken thighs', 'quantity' => '1', 'unit' => 'kg', 'nutrition_food_id' => $skin->id],
            ['name' => 'whole peppercorns', 'quantity' => '2.3', 'unit' => 'g', 'nutrition_food_id' => $dressing->id],
            ['name' => 'soy sauce', 'quantity' => '120', 'unit' => 'g', 'nutrition_food_id' => $soy->id],
        ]);

        $breakdown = app(\App\Services\RecipeNutritionService::class)->breakdown($recipe->fresh());

        $this->assertTrue($breakdown['has_warnings']);
        $this->assertSame('chicken thighs', $breakdown['rows'][0]['name']); // biggest first
        $this->assertEqualsWithDelta(1.0, collect($breakdown['rows'])->sum('share'), 0.0001);
        $chicken = collect($breakdown['rows'])->firstWhere('name', 'chicken thighs');
        $pepper = collect($breakdown['rows'])->firstWhere('name', 'whole peppercorns');
        $this->assertStringContainsString('very energy-dense', $chicken['warnings'][0]);
        $this->assertStringContainsString('higher than any real food', $pepper['warnings'][0]);
        $this->assertNotNull($breakdown['recipe_warning']); // about 1100 kcal per serving

        $this->actingAs($this->admin());
        $this->get("/admin/recipes/{$recipe->id}/edit")->assertOk()->assertSee('Where the calories come from')->assertSee('Check this match');
        $this->get('/admin/recipes')->assertSee('Check calories');
    }

    public function test_a_sensible_recipe_has_no_calorie_warnings(): void
    {
        $thigh = $this->kcalFood(11, 'Chicken, thigh, meat and skin, raw', 211);
        $pepper = $this->kcalFood(12, 'Spices, pepper, black', 251);
        $soy = $this->kcalFood(13, 'Soy sauce', 53);
        $recipe = $this->recipe('Sensible', ['servings' => 4], [
            ['name' => 'chicken thighs', 'quantity' => '1', 'unit' => 'kg', 'nutrition_food_id' => $thigh->id],
            ['name' => 'whole peppercorns', 'quantity' => '2.3', 'unit' => 'g', 'nutrition_food_id' => $pepper->id],
            ['name' => 'soy sauce', 'quantity' => '120', 'unit' => 'g', 'nutrition_food_id' => $soy->id],
        ]);

        $breakdown = app(\App\Services\RecipeNutritionService::class)->breakdown($recipe->fresh());

        $this->assertFalse($breakdown['has_warnings']);
        $this->assertEqualsWithDelta(544, $breakdown['per_serving_kcal'], 1); // (2110 + 5.8 + 63.6) / 4
    }

    public function test_breakdown_skips_alternatives_and_unconnected_ingredients(): void
    {
        $food = $this->kcalFood(21, 'Rice', 130);
        $recipe = $this->recipe('Partial Rows', ['servings' => 1], [
            ['name' => 'rice', 'quantity' => '100', 'unit' => 'g', 'nutrition_food_id' => $food->id],
            ['name' => 'tofu', 'quantity' => '100', 'unit' => 'g', 'nutrition_food_id' => $food->id, 'is_substitute' => true],
            ['name' => 'salt', 'quantity' => '1', 'unit' => 'tsp'],
        ]);

        $rows = app(\App\Services\RecipeNutritionService::class)->breakdown($recipe->fresh())['rows'];

        $this->assertCount(1, $rows);
        $this->assertSame('rice', $rows[0]['name']);
    }

    public function test_search_usda_defaults_to_plain_foods_and_lists_complete_records_first(): void
    {
        config(['services.usda.key' => 'test-key']);
        Http::fake(['*foods/search*' => Http::response(['foods' => [
            $this->usdaFood(1, 'Gappy first in USDA order', false),
            $this->usdaFood(2, 'Complete second', true),
            $this->usdaFood(3, 'Complete third', true),
        ]])]);
        $this->actingAs($this->admin());

        $response = $this->getJson('/admin/nutrition/search?query=chicken+thigh')->assertOk();

        $this->assertSame([2, 3, 1], collect($response->json('foods'))->pluck('fdc_id')->all());
        $this->assertSame([true, true, false], collect($response->json('foods'))->pluck('complete')->all());
        Http::assertSent(fn ($request) => str_contains(urldecode($request->url()), 'dataType=Foundation,SR Legacy'));
    }

    public function test_search_usda_can_include_store_brands_on_request(): void
    {
        config(['services.usda.key' => 'test-key']);
        Http::fake(['*foods/search*' => Http::response(['foods' => [$this->usdaFood(5, 'Branded thing', false)]])]);
        $this->actingAs($this->admin());

        $this->getJson('/admin/nutrition/search?query=beef+brands&brands=1')->assertOk()->assertJsonPath('foods.0.fdc_id', 5);

        Http::assertSent(fn ($request) => ! str_contains($request->url(), 'dataType'));
    }

    public function test_every_approved_catalogue_ingredient_has_a_usda_search_hint(): void
    {
        $this->seed(\Database\Seeders\IngredientCatalogSeeder::class);
        $hints = config('usda_search_hints');

        $missing = IngredientCatalog::where('is_approved', true)->pluck('canonical_name')
            ->reject(fn ($name) => isset($hints[mb_strtolower($name)]['search']) && filled($hints[mb_strtolower($name)]['search']))
            ->values()->all();

        $this->assertSame([], $missing, 'Add a search hint for these ingredients in config/usda_search_hints.php: '.implode(', ', $missing));
    }

    public function test_the_edit_form_ships_the_hints_to_the_page(): void
    {
        $this->approve('rice');
        $this->actingAs($this->admin());

        $this->get('/admin/recipes/create')->assertOk()
            ->assertSee('spices pepper black', false)
            ->assertSee('chicken broilers or fryers thigh meat and skin raw', false)
            ->assertSee('data-usda-hint', false);
    }

    public function test_suggest_searches_usda_with_the_hint_phrase_not_the_plain_name(): void
    {
        config(['services.usda.key' => 'test-key']);
        $this->approve('whole peppercorns');
        Http::fake(['*foods/search*' => Http::response(['foods' => [$this->usdaFood(77, 'Spices, pepper, black', true)]])]);
        $this->actingAs($this->admin());

        $this->getJson('/admin/nutrition/suggest?names[]=whole+peppercorns')->assertOk()
            ->assertJsonPath('suggestions.whole peppercorns.fdc_id', 77);

        Http::assertSent(fn ($request) => str_contains(urldecode($request->url()), 'query=spices pepper black') || str_contains($request->url(), 'query=spices+pepper+black') || str_contains($request->url(), 'query=spices%20pepper%20black'));
    }

    public function test_a_link_to_a_local_nutrition_food_survives_editing_and_saving(): void
    {
        $this->approve('rice');
        $local = NutritionFood::create(['description' => 'House rice', 'normalized_name' => 'house rice', 'source' => 'local', 'nutrients' => ['calories' => 130, 'protein' => 2, 'carbs' => 28, 'fat' => 0, 'fiber' => 0, 'sodium' => 0, 'sugar' => 0]]);
        $recipe = $this->recipe('Local Food Link', ['servings' => 1], [['name' => 'rice', 'quantity' => '1', 'unit' => 'cup', 'nutrition_food_id' => $local->id, 'nutrition_grams' => 200]]);
        $this->actingAs($this->admin());

        $this->get("/admin/recipes/{$recipe->id}/edit")->assertOk()
            ->assertSee('Saved food record: House rice (not from USDA)', false)
            ->assertSee('name="ingredients[0][nutrition_food_id]" value="'.$local->id.'"', false);

        // The form sends the saved food id back with the weight but no USDA id: that must save, and keep the link.
        $this->put("/admin/recipes/{$recipe->id}", ['name' => 'Local Food Link', 'instructions' => 'Cook.', 'servings' => 1, 'ingredients' => [
            ['name' => 'rice', 'quantity' => '1', 'unit' => 'cup', 'nutrition_fdc_id' => '', 'nutrition_food_id' => $local->id, 'nutrition_grams' => 200],
        ]])->assertSessionHasNoErrors();

        $ingredient = $recipe->fresh()->ingredients()->first();
        $this->assertSame($local->id, $ingredient->nutrition_food_id);
        $this->assertEquals(200, $ingredient->nutrition_grams);
        $this->assertEquals(260, $recipe->fresh()->calories);     // 200 g x 130 kcal per 100 g
    }

    public function test_a_weight_with_no_food_chosen_is_still_rejected_with_a_clear_message(): void
    {
        $this->approve('rice');
        $this->actingAs($this->admin());

        $this->post('/admin/recipes', ['name' => 'Weight Only', 'instructions' => 'Cook.', 'ingredients' => [['name' => 'rice', 'quantity' => '1', 'unit' => 'cup', 'nutrition_grams' => 200]]])
            ->assertSessionHasErrors('ingredients.0.nutrition_fdc_id');
        $this->assertSame(0, Recipe::where('name', 'Weight Only')->count());
    }
}
