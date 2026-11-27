<?php

namespace Tests\Unit;

use App\Models\Ingredient;
use App\Models\Recipe;
use App\Services\SecondaryDishPlanner;
use Tests\TestCase;

class SecondaryDishPlannerTest extends TestCase
{
    public function test_side_uses_a_different_method_and_no_overlapping_main_ingredient(): void
    {
        // A grilled eggplant main must not get a grilled eggplant side.
        $main = $this->recipe('Inihaw na Talong', 'Grill the eggplant.', ['eggplant', 'tomatoes']);

        $side = (new SecondaryDishPlanner)->forRecipe($main);

        $this->assertNotSame('Grilled Talong', $side['name']);
        $this->assertNotSame('Inihaw na Talong', $side['name']);
        $this->assertArrayHasKey('ingredients', $side);
        $this->assertArrayHasKey('steps', $side);
        $this->assertArrayNotHasKey('method', $side, 'internal matching fields are not exposed');
        $this->assertArrayNotHasKey('main_ingredient', $side);
        $sideIngredients = collect($side['ingredients'])->pluck('name')->implode(' ');
        $this->assertStringNotContainsString('eggplant', $sideIngredients);
    }

    public function test_same_main_dish_always_gets_the_same_side(): void
    {
        $main = $this->recipe('Chicken Tinola', 'Simmer the chicken with ginger.', ['chicken', 'green papaya']);
        $planner = new SecondaryDishPlanner;

        $this->assertSame($planner->forRecipe($main), $planner->forRecipe($main));
        $this->assertNotSame('Ensaladang Papaya', $planner->forRecipe($main)['name'], 'papaya is already in the main dish');
    }

    public function test_no_main_dish_still_returns_a_usable_side(): void
    {
        $side = (new SecondaryDishPlanner)->forRecipe(null);

        $this->assertNotEmpty($side['name']);
        $this->assertNotEmpty($side['steps']);
    }

    private function recipe(string $name, string $instructions, array $ingredients): Recipe
    {
        $recipe = new Recipe(['name' => $name, 'instructions' => $instructions]);
        $recipe->setRelation('ingredients', collect($ingredients)->map(fn ($n) => new Ingredient(['name' => $n])));

        return $recipe;
    }
}
