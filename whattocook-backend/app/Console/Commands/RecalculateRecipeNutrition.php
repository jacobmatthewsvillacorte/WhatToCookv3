<?php

namespace App\Console\Commands;

use App\Models\Recipe;
use App\Services\RecipeNutritionService;
use Illuminate\Console\Command;

class RecalculateRecipeNutrition extends Command
{
    protected $signature = 'recipes:recalculate-nutrition {--dry-run : Show what would change without saving}';

    protected $description = 'Recompute every recipe\'s saved per-serving calories, protein, carbs and fat from its linked USDA foods.';

    public function handle(RecipeNutritionService $nutrition): int
    {
        $changed = 0;
        $skipped = 0;
        Recipe::with('ingredients.nutritionFood')->orderBy('id')->each(function (Recipe $recipe) use ($nutrition, &$changed, &$skipped) {
            // Recipes with no USDA link keep their hand-entered values; recalculating would zero them.
            if ($recipe->ingredients->reject(fn ($item) => $item->is_substitute)->whereNotNull('nutrition_food_id')->isEmpty()) {
                $skipped++;

                return;
            }

            $after = $nutrition->macrosToStore($nutrition->calculate($recipe));
            $before = $recipe->only(['calories', 'protein', 'carbs', 'fat']);

            if (collect($after)->contains(fn ($value, $key) => ($value === null) !== (($before[$key] ?? null) === null) || ($value !== null && abs((float) $value - (float) $before[$key]) > 0.005))) {
                $changed++;
                $this->line(sprintf('%s: %s kcal -> %s kcal', $recipe->name, round((float) $before['calories']), ($after['calories'] === null ? 'empty' : round((float) $after['calories']))));
                if (! $this->option('dry-run')) {
                    $recipe->update($after);
                }
            }
        });

        $this->info(($this->option('dry-run') ? 'Would change ' : 'Changed ').$changed." recipe(s). Left {$skipped} recipe(s) with no USDA link untouched.");

        return self::SUCCESS;
    }
}
