<?php

namespace Tests\Unit;

use App\Models\HouseholdProfile;
use App\Models\Ingredient;
use App\Models\Recipe;
use App\Services\LowSugarMealPolicy;
use Tests\TestCase;

class LowSugarMealPolicyTest extends TestCase
{
    private LowSugarMealPolicy $policy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->policy = new LowSugarMealPolicy;
    }

    public function test_low_sugar_status_comes_only_from_health_conditions(): void
    {
        $this->assertTrue($this->policy->isLowSugarProfile(new HouseholdProfile(['health_conditions' => ['diabetic']])));
        $this->assertTrue($this->policy->isLowSugarProfile(new HouseholdProfile(['health_conditions' => ['low_sugar']])));
        $this->assertTrue($this->policy->isLowSugarProfile(new HouseholdProfile(['health_conditions' => ['Type 2 Diabetes']])));
        $this->assertTrue($this->policy->isLowSugarProfile(new HouseholdProfile(['health_conditions' => ['low sugar']])));
        $this->assertFalse($this->policy->isLowSugarProfile(new HouseholdProfile(['health_conditions' => ['hypertension']])));
        $this->assertFalse($this->policy->isLowSugarProfile(new HouseholdProfile([])));
        $this->assertFalse($this->policy->isLowSugarProfile(null));
    }

    public function test_condiments_and_word_fragments_do_not_count_as_vegetables_for_low_sugar_plans(): void
    {
        $this->assertFalse($this->policy->hasProteinAndVegetables($this->recipe('Chicken in sauce', ['chicken', 'tomato sauce'])));
        $this->assertFalse($this->policy->hasProteinAndVegetables($this->recipe('Chupon pork', ['pork', 'chupon'])));
        $this->assertTrue($this->policy->hasProteinAndVegetables($this->recipe('Chicken stew', ['chicken', 'tomatoes'])));
        $this->assertTrue($this->policy->hasProteinAndVegetables($this->recipe('Fish sinigang', ['bangus', 'kangkong', 'string beans'])));
    }

    public function test_sugary_detection_allows_sugar_free_items(): void
    {
        $this->assertTrue($this->policy->isSugaryText('brown sugar'));
        $this->assertTrue($this->policy->isSugaryText('Sweet and sour sauce'));
        $this->assertTrue($this->policy->isSugaryText('ketchup'));
        $this->assertFalse($this->policy->isSugaryText('sugar-free soy sauce'));
        $this->assertFalse($this->policy->isSugaryText('sugar free gelatin'));
        $this->assertFalse($this->policy->isSugaryText('sugarcane vinegar'), 'whole-word match only');
        $this->assertFalse($this->policy->isSugaryText('garlic'));
    }

    public function test_balanced_plate_needs_protein_and_vegetables_without_a_staple_carb(): void
    {
        $this->assertTrue($this->policy->hasProteinAndVegetables($this->recipe('Chicken Tinola', ['chicken', 'green papaya'])));
        $this->assertFalse($this->policy->hasProteinAndVegetables($this->recipe('Plain Chicken', ['chicken', 'garlic'])));
        // Regression: the staple pattern used to say "race" instead of "rice", so rice dishes slipped through.
        $this->assertFalse($this->policy->hasProteinAndVegetables($this->recipe('Chicken Rice Bowl', ['chicken', 'tomato', 'rice'])));
        $this->assertFalse($this->policy->hasProteinAndVegetables($this->recipe('Pancit', ['pork', 'cabbage', 'noodles'])));
    }

    public function test_only_low_sugar_diners_are_restricted(): void
    {
        $riceBowl = $this->recipe('Chicken Rice Bowl', ['chicken', 'tomato', 'rice']);
        $sweetAndSour = $this->recipe('Sweet and Sour Fish', ['fish', 'tomato', 'sugar']);
        $tinola = $this->recipe('Chicken Tinola', ['chicken', 'green papaya']);

        $this->assertTrue($this->policy->allows($riceBowl, false), 'a normal household keeps starch dishes');
        $this->assertTrue($this->policy->allows($sweetAndSour, false));
        $this->assertFalse($this->policy->allows($riceBowl, true));
        $this->assertFalse($this->policy->allows($sweetAndSour, true));
        $this->assertTrue($this->policy->allows($tinola, true));
    }

    public function test_carb_side_gives_low_sugar_diners_a_smaller_diabetic_friendly_portion(): void
    {
        $profiles = collect([
            tap(new HouseholdProfile(['name' => 'Lola', 'health_conditions' => ['diabetic']]), fn ($p) => $p->id = 1),
            tap(new HouseholdProfile(['name' => 'Mika', 'health_conditions' => []]), fn ($p) => $p->id = 2),
        ]);

        $side = $this->policy->carbSide($profiles, 'white_rice');

        $this->assertSame('1 cup steamed rice', $side['default']);
        $this->assertTrue($side['per_member'][0]['diabetic_friendly']);
        $this->assertStringStartsWith('1/2 cup steamed brown rice', $side['per_member'][0]['carb']);
        $this->assertFalse($side['per_member'][1]['diabetic_friendly']);
        $this->assertSame('1 cup steamed rice', $side['per_member'][1]['carb']);
        $this->assertSame('1 medium kamote', $this->policy->carbSide($profiles, 'sweet_potato')['default']);
        $this->assertSame('1 cup steamed rice', $this->policy->carbSide($profiles, 'unknown')['default']);
    }

    public function test_diabetic_note_appears_only_with_a_low_sugar_diner(): void
    {
        $this->assertNull($this->policy->diabeticFriendlyNote([new HouseholdProfile(['health_conditions' => []])]));
        $this->assertStringContainsString('not medical advice', (string) $this->policy->diabeticFriendlyNote([new HouseholdProfile(['health_conditions' => ['diabetic']])]));
    }

    private function recipe(string $name, array $ingredients): Recipe
    {
        $recipe = new Recipe(['name' => $name, 'instructions' => 'Cook.']);
        $recipe->setRelation('ingredients', collect($ingredients)->map(fn ($n) => new Ingredient(['name' => $n])));

        return $recipe;
    }
}
