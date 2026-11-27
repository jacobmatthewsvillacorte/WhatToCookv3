<?php

namespace Tests\Unit;

use App\Models\Ingredient;
use App\Models\PantryItem;
use App\Models\Recipe;
use App\Services\LowSugarMealPolicy;
use App\Services\MealInsights;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class MealInsightsTest extends TestCase
{
    private MealInsights $insights;

    protected function setUp(): void
    {
        parent::setUp();
        $this->insights = new MealInsights(new LowSugarMealPolicy);
    }

    public function test_vegetable_rich_lean_dish_scores_a(): void
    {
        // Chopsuey-like: 220 kcal, 14 g protein, 10 g fat, 3+ vegetables.
        $health = $this->insights->health($this->recipe(['calories' => 220, 'protein' => 14, 'carbs' => 16, 'fat' => 10],
            ['chicken', 'cabbage', 'carrot', 'broccoli', 'bell pepper']));

        $this->assertSame('A', $health['grade']);
        $this->assertContains('4 vegetables', array_column($health['reasons'], 'text'));
    }

    public function test_rich_high_calorie_dish_without_vegetables_scores_low_and_says_why(): void
    {
        // Adobo-like: 640 kcal, 41 g fat, no vegetables, sugar in the sauce.
        $health = $this->insights->health($this->recipe(['calories' => 640, 'protein' => 43, 'carbs' => 3, 'fat' => 41],
            ['chicken thighs', 'soy sauce', 'brown sugar']));

        $this->assertContains($health['grade'], ['D', 'E']);
        $texts = array_column($health['reasons'], 'text');
        $this->assertContains('No vegetables', $texts);
        $this->assertContains('High in fat', $texts);
        $this->assertContains('Contains added sugar', $texts);
        $this->assertContains('High calorie (640 kcal)', $texts);
    }

    public function test_missing_nutrition_gives_no_grade_and_no_nutrition_tags(): void
    {
        $recipe = $this->recipe(['calories' => null, 'carbs' => null], ['cabbage', 'carrot', 'broccoli']);

        $this->assertNull($this->insights->health($recipe), 'no guessing a grade from vegetables alone');
        $this->assertSame(-1, $this->insights->healthScore($recipe), 'sorts last');
        $tags = $this->insights->tags($recipe)['tags'];
        $this->assertNotContains('light', $tags);
        $this->assertNotContains('low_sugar', $tags);
    }

    public function test_vegetables_are_whole_words_and_condiments_do_not_count(): void
    {
        $health = $this->insights->health($this->recipe(['calories' => 300, 'protein' => 10, 'carbs' => 20, 'fat' => 10],
            ['tomato sauce', 'tomato paste', 'chupon', 'tomatoes', 'carrots']));

        $this->assertContains('2 vegetables', array_column($health['reasons'], 'text'));
    }

    public function test_tags_follow_documented_rules(): void
    {
        $quickLight = $this->recipe(['name' => 'Chopsuey', 'prep_time' => 10, 'cook_time' => 20, 'calories' => 220, 'carbs' => 16, 'difficulty' => 'easy'], ['cabbage', 'carrot']);
        $this->assertSame(['quick', 'light', 'low_sugar', 'kid_friendly'], $this->insights->tags($quickLight)['tags']);

        $spicyStew = $this->recipe(['name' => 'Bicol Express', 'description' => 'Pork stew in coconut milk', 'prep_time' => 20, 'cook_time' => 40, 'calories' => 400, 'carbs' => 7], ['pork', 'siling labuyo', 'coconut milk']);
        $tags = $this->insights->tags($spicyStew)['tags'];
        $this->assertNotContains('kid_friendly', $tags, 'chili is not kid-friendly');
        $this->assertContains('comfort', $tags);
        $this->assertNotContains('quick', $tags);

        $tinola = $this->recipe(['name' => 'Tinolang Manok', 'calories' => 250, 'carbs' => 8], ['chicken', 'chili leaves', 'green papaya']);
        $this->assertContains('kid_friendly', $this->insights->tags($tinola)['tags'], 'chili leaves are not spicy');

        $raw = $this->recipe(['name' => 'Kinilaw na Isda', 'calories' => 180, 'carbs' => 6], ['tuna', 'vinegar']);
        $this->assertNotContains('kid_friendly', $this->insights->tags($raw)['tags'], 'raw fish is not for small children');
    }

    public function test_use_it_up_lists_the_expiring_ingredients(): void
    {
        $recipe = $this->recipe(['name' => 'Ginisang Monggo'], ['mung beans', 'spinach leaves', 'garlic']);

        $result = $this->insights->tags($recipe, ['spinach']);

        $this->assertContains('use_it_up', $result['tags']);
        $this->assertSame(['spinach leaves'], $result['uses_expiring']);
        $this->assertNotContains('use_it_up', $this->insights->tags($recipe, ['pork'])['tags']);

        $tortang = $this->recipe(['name' => 'Tortang Talong'], ['eggplant', 'oil for frying']);
        $this->assertSame([], $this->insights->tags($tortang, ['egg'])['uses_expiring'], 'egg is not eggplant');
        $this->assertSame(['eggplant'], $this->insights->tags($tortang, ['eggplants'])['uses_expiring'], 'plural pantry name');
        $boiled = $this->recipe(['name' => 'Boiled eggs'], ['boiled eggs']);
        $this->assertSame([], $this->insights->tags($boiled, ['oil'])['uses_expiring'], 'oil is not boiled');
    }

    public function test_expiring_items_are_today_to_three_days_soonest_first(): void
    {
        $today = CarbonImmutable::parse('2026-11-28');
        $pantry = collect([
            new PantryItem(['name' => 'tofu', 'expiry_date' => '2026-12-02', 'freshness_status' => 'fresh']),
            new PantryItem(['name' => 'kangkong', 'expiry_date' => '2026-12-01', 'freshness_status' => 'fresh']),
            new PantryItem(['name' => 'spinach', 'expiry_date' => '2026-11-30', 'freshness_status' => 'fresh']),
            new PantryItem(['name' => 'milk', 'expiry_date' => '2026-11-28', 'freshness_status' => 'fresh']),
            new PantryItem(['name' => 'rice', 'expiry_date' => '2027-05-01', 'freshness_status' => 'fresh']),
            new PantryItem(['name' => 'yesterday bread', 'expiry_date' => '2026-11-27', 'freshness_status' => 'fresh']),
            new PantryItem(['name' => 'salt', 'expiry_date' => null, 'freshness_status' => 'fresh']),
        ]);

        $items = $this->insights->expiringItems($pantry, $today);

        // Same window as Home's "Use soon" (0–3 days); past-due and day 4 are excluded.
        $this->assertSame(['milk', 'spinach', 'kangkong'], array_column($items, 'name'));
        $this->assertSame([0, 2, 3], array_column($items, 'days_left'));
    }

    private function recipe(array $attributes, array $ingredients): Recipe
    {
        $recipe = new Recipe(array_merge(['name' => 'Test dish', 'description' => ''], $attributes));
        $recipe->setRelation('ingredients', collect($ingredients)->map(fn ($n) => new Ingredient(['name' => $n])));

        return $recipe;
    }
}
