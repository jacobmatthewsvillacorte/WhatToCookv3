<?php

namespace App\Services;

use App\Models\Ingredient;
use App\Models\Recipe;

class RecipeNutritionService
{
    private const NUTRIENTS = ['calories', 'protein', 'carbs', 'fat', 'fiber', 'sodium', 'sugar'];

    /** Returns recipe totals and per-serving nutrition, all derived on the server. */
    public function calculate(Recipe $recipe): array
    {
        $recipe->loadMissing('ingredients.nutritionFood');
        $totals = array_fill_keys(self::NUTRIENTS, 0.0);
        $unmatched = [];
        $unknownNutrients = array_fill_keys(self::NUTRIENTS, []);

        // Alternatives ("or use tofu") are not extra food in the dish, so they never count toward totals.
        foreach ($recipe->ingredients->reject(fn ($item) => $item->is_substitute) as $ingredient) {
            $grams = $this->gramsFor($ingredient);
            if (! $ingredient->nutritionFood || $grams === null) {
                $unmatched[] = ['ingredient_id' => $ingredient->id, 'name' => $ingredient->name, 'reason' => ! $ingredient->nutritionFood ? 'nutrition_food_not_linked' : 'quantity_cannot_be_converted_to_grams'];

                continue;
            }
            foreach (self::NUTRIENTS as $nutrient) {
                if (! $this->hasNutrient($ingredient->nutritionFood->nutrients ?? [], $nutrient, $ingredient->nutritionFood->source)) {
                    $unknownNutrients[$nutrient][] = $ingredient->name;
                    continue;
                }
                $totals[$nutrient] += ((float) ($ingredient->nutritionFood->nutrients[$nutrient] ?? 0)) * $grams / 100;
            }
        }

        $servings = max(1, (int) ($recipe->servings ?: 1));
        $round = fn (array $values) => collect($values)->map(fn ($value) => round($value, 2))->all();

        $unknownNutrients = collect($unknownNutrients)->filter()->map(fn ($ingredients) => array_values(array_unique($ingredients)))->all();
        $ingredientCoverageComplete = $unmatched === [];
        $nutritionComplete = $ingredientCoverageComplete && $unknownNutrients === [];

        return [
            'recipe_id' => $recipe->id,
            'servings' => $servings,
            'totals' => $round($totals),
            'per_serving' => $round(collect($totals)->map(fn ($value) => $value / $servings)->all()),
            'unmatched_ingredients' => $unmatched,
            // Retained for existing clients: all ingredients were included.
            'is_complete' => $ingredientCoverageComplete,
            'is_nutrition_complete' => $nutritionComplete,
            'data_status' => $nutritionComplete ? 'complete' : ($ingredientCoverageComplete ? 'partial' : 'incomplete'),
            'unknown_nutrients' => $unknownNutrients,
            'disclaimer' => 'Nutrition is an estimate from linked food records, not medical advice. Do not use partial results for medical decisions.',
        ];
    }

    public function updateRecipeMacros(Recipe $recipe): array
    {
        $nutrition = $this->calculate($recipe);
        $recipe->update($this->macrosToStore($nutrition));

        return $nutrition;
    }

    /**
     * Calories, protein, carbs and fat are stored only when every ingredient is counted and those four values are
     * known. A partial sum would look like a real (and far too low) number to the app, so it is stored as empty instead.
     */
    public function macrosToStore(array $nutrition): array
    {
        $keys = ['calories', 'protein', 'carbs', 'fat'];
        $reliable = $nutrition['is_complete'] && array_intersect($keys, array_keys($nutrition['unknown_nutrients'])) === [];

        return collect($keys)->mapWithKeys(fn ($key) => [$key => $reliable ? $nutrition['per_serving'][$key] : null])->all();
    }

    private function gramsFor(Ingredient $ingredient): ?float
    {
        if ($ingredient->nutrition_grams !== null) {
            return (float) $ingredient->nutrition_grams;
        }
        return $this->gramsFromQuantity((string) $ingredient->quantity, (string) $ingredient->unit);
    }

    /** Grams for a plain weight quantity such as "2 kg" or "1 1/2 lb"; null for cups, pieces and the like. */
    public function gramsFromQuantity(?string $quantityText, ?string $unitText): ?float
    {
        $quantity = $this->number((string) $quantityText);
        if ($quantity === null || $quantity <= 0) {
            return null;
        }

        return match (strtolower(trim((string) $unitText))) {
            'g', 'gram', 'grams' => $quantity,
            'kg', 'kilogram', 'kilograms' => $quantity * 1000,
            'mg', 'milligram', 'milligrams' => $quantity / 1000,
            'oz', 'ounce', 'ounces' => $quantity * 28.3495,
            'lb', 'lbs', 'pound', 'pounds' => $quantity * 453.592,
            default => null,
        };
    }

    private function number(string $value): ?float
    {
        $value = trim($value);
        if (is_numeric($value)) {
            return (float) $value;
        }
        if (preg_match('/^(\d+)\s*\/\s*(\d+)$/', $value, $matches) && (int) $matches[2] !== 0) {
            return (int) $matches[1] / (int) $matches[2];
        }
        if (preg_match('/^(\d+)\s+(\d+)\s*\/\s*(\d+)$/', $value, $matches) && (int) $matches[3] !== 0) {
            return (int) $matches[1] + ((int) $matches[2] / (int) $matches[3]);
        }

        return null;
    }

    private function hasNutrient(array $nutrients, string $nutrient, ?string $source): bool
    {
        if (array_key_exists('available_nutrients', $nutrients)) {
            return in_array($nutrient, $nutrients['available_nutrients'] ?? [], true);
        }

        // Local records created before coverage tracking have explicit keys.
        // Legacy USDA caches cannot be verified safely.
        return $source !== 'usda' && array_key_exists($nutrient, $nutrients);
    }
}
