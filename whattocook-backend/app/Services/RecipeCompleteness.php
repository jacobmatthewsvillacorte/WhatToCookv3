<?php

namespace App\Services;

use App\Models\Recipe;

/**
 * Tells an admin what is still missing on a recipe: photo, description, times
 * and how much of its nutrition is connected to USDA records.
 * Nutrition status reuses RecipeNutritionService so the list, the editor and the
 * app all agree on what "complete" means.
 */
class RecipeCompleteness
{
    public function __construct(private readonly RecipeNutritionService $nutrition) {}

    /**
     * @return array{
     *   ready: bool,
     *   missing: list<string>,
     *   checks: array<string, array{ok: bool, label: string, detail: string}>,
     *   nutrition: array{status: string, linked: int, total: int, no_weight: int, per_serving: array<string, float|int>}
     * }
     */
    public function assess(Recipe $recipe): array
    {
        $recipe->loadMissing('ingredients.nutritionFood');
        $nutrition = $this->nutrition->calculate($recipe);

        $total = $recipe->ingredients->reject(fn ($item) => $item->is_substitute)->count();
        $unlinked = collect($nutrition['unmatched_ingredients'])->where('reason', 'nutrition_food_not_linked')->count();
        $noWeight = collect($nutrition['unmatched_ingredients'])->where('reason', 'quantity_cannot_be_converted_to_grams')->count();
        $linked = $total - $unlinked;
        $status = $total === 0 ? 'incomplete' : $nutrition['data_status'];

        $checks = [
            // The app only shows uploaded files (Recipe::image_url), so a link to an outside site does not count.
            'photo' => [
                'ok' => filled($recipe->image_url),
                'label' => 'Photo',
                'detail' => filled($recipe->image_url) ? 'Has a photo' : (filled($recipe->image) ? 'Only an outside link, which the app does not show. Upload the picture.' : 'No photo yet'),
            ],
            'description' => [
                'ok' => filled(trim((string) $recipe->description)),
                'label' => 'Description',
                'detail' => filled(trim((string) $recipe->description)) ? 'Has a description' : 'No description yet',
            ],
            'times' => [
                'ok' => $recipe->prep_time !== null || $recipe->cook_time !== null,
                'label' => 'Times',
                'detail' => ($recipe->prep_time !== null || $recipe->cook_time !== null) ? 'Has prep or cook time' : 'No prep or cook time',
            ],
            'nutrition' => [
                'ok' => $status === 'complete',
                'label' => 'Nutrition',
                'detail' => match (true) {
                    $status === 'complete' => 'All ingredients linked to USDA',
                    $unlinked > 0 && $noWeight > 0 => "{$unlinked} of {$total} ingredients not linked to USDA; {$noWeight} linked ingredient(s) need a weight",
                    $unlinked > 0 => "{$unlinked} of {$total} ingredients not linked to USDA",
                    $noWeight > 0 => "{$noWeight} linked ingredient(s) need a weight in grams",
                    default => 'The USDA records you picked have no value for: '.$this->unknownSummary($nutrition['unknown_nutrients'] ?? []).'. Pick a different USDA record for those ingredients (a plain "SR Legacy" or "Foundation" food usually has everything).',
                },
            ],
        ];

        return [
            'ready' => collect($checks)->every(fn ($check) => $check['ok']),
            'missing' => collect($checks)->reject(fn ($check) => $check['ok'])->keys()->all(),
            'checks' => $checks,
            'breakdown' => $this->nutrition->breakdown($recipe),
            'nutrition' => [
                'status' => $status,
                'linked' => $linked,
                'total' => $total,
                'no_weight' => $noWeight,
                'per_serving' => $nutrition['per_serving'],
            ],
        ];
    }

    /** "fiber (potatoes, carrots); sugar (potatoes)" from RecipeNutritionService's unknown_nutrients map. */
    private function unknownSummary(array $unknown): string
    {
        return collect($unknown)
            ->map(fn ($ingredients, $nutrient) => $nutrient.' ('.implode(', ', $ingredients).')')
            ->implode('; ') ?: 'some nutrients';
    }
}
