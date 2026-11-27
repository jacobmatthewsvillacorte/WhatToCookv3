<?php

namespace App\Services;

use App\Models\Recipe;

/**
 * Picks a light Filipino side dish that complements the main dish: a different cooking
 * method and no overlapping main ingredient (feature by Josh). Deterministic: the same
 * main dish always gets the same side. The single source for secondary dishes.
 */
class SecondaryDishPlanner
{
    /**
     * @param  string[]  $avoidNames  sides used on recent meals; the best match that is not
     *                                in this list wins, so a plan rotates its sides. If every
     *                                suitable side was used recently, the best match is reused.
     */
    public function forRecipe(?Recipe $main, array $avoidNames = []): array
    {
        $mainIngredients = $main?->ingredients->pluck('name')->map(fn ($name) => strtolower((string) $name))->all() ?? [];
        $instructions = strtolower(($main?->name ?? '').' '.($main?->instructions ?? ''));
        $mainMethod = match (true) {
            str_contains($instructions, 'grill'), str_contains($instructions, 'inasal') => 'grill',
            str_contains($instructions, 'fry'), str_contains($instructions, 'pan-fry') => 'fry',
            str_contains($instructions, 'kinilaw'), str_contains($instructions, 'raw') => 'no_cook',
            str_contains($instructions, 'steam') => 'steam',
            str_contains($instructions, 'boil'), str_contains($instructions, 'simmer') => 'boil',
            str_contains($instructions, 'saute'), str_contains($instructions, 'sauté'), str_contains($instructions, 'stir-fry') => 'saute',
            default => 'other',
        };
        $dishes = [
            ['name' => 'Ensaladang Pipino at Kamatis', 'type' => 'salad', 'main_ingredient' => 'cucumber', 'method' => 'no_cook', 'ingredients' => [['name' => 'cucumber', 'quantity' => '1', 'unit' => 'pc'], ['name' => 'tomatoes', 'quantity' => '2', 'unit' => 'pcs'], ['name' => 'red onion', 'quantity' => '1/4', 'unit' => 'pc'], ['name' => 'calamansi', 'quantity' => '2', 'unit' => 'pcs']], 'steps' => ['Wash and slice the cucumber, tomatoes, and onion.', 'Toss with calamansi juice and serve chilled.']],
            ['name' => 'Steamed Pechay', 'type' => 'vegetable', 'main_ingredient' => 'pechay', 'method' => 'steam', 'ingredients' => [['name' => 'pechay', 'quantity' => '1', 'unit' => 'bundle'], ['name' => 'garlic', 'quantity' => '2', 'unit' => 'cloves']], 'steps' => ['Wash the pechay and trim the ends.', 'Steam until just tender, then top with chopped garlic.']],
            ['name' => 'Nilagang Sayote at Karot', 'type' => 'vegetable soup', 'main_ingredient' => 'sayote', 'method' => 'boil', 'ingredients' => [['name' => 'sayote', 'quantity' => '1', 'unit' => 'pc'], ['name' => 'carrot', 'quantity' => '1', 'unit' => 'pc'], ['name' => 'water', 'quantity' => '3', 'unit' => 'cups']], 'steps' => ['Slice the sayote and carrot.', 'Boil in water until tender and season lightly with salt.']],
            ['name' => 'Ginisang Kangkong', 'type' => 'vegetable', 'main_ingredient' => 'kangkong', 'method' => 'saute', 'ingredients' => [['name' => 'kangkong', 'quantity' => '1', 'unit' => 'bundle'], ['name' => 'garlic', 'quantity' => '3', 'unit' => 'cloves'], ['name' => 'water', 'quantity' => '2', 'unit' => 'tbsp']], 'steps' => ['Wash and cut the kangkong.', 'Soften garlic in a pan, add kangkong and water, then cover until just wilted.']],
            ['name' => 'Grilled Talong', 'type' => 'vegetable', 'main_ingredient' => 'eggplant', 'method' => 'grill', 'ingredients' => [['name' => 'eggplant', 'quantity' => '2', 'unit' => 'pcs'], ['name' => 'calamansi', 'quantity' => '2', 'unit' => 'pcs']], 'steps' => ['Grill the eggplants until soft and lightly charred.', 'Cool, peel, and serve with calamansi.']],
            ['name' => 'Ensaladang Papaya', 'type' => 'salad', 'main_ingredient' => 'green papaya', 'method' => 'no_cook', 'ingredients' => [['name' => 'green papaya', 'quantity' => '1/2', 'unit' => 'pc'], ['name' => 'tomatoes', 'quantity' => '1', 'unit' => 'pc'], ['name' => 'calamansi', 'quantity' => '3', 'unit' => 'pcs']], 'steps' => ['Peel and shred the green papaya, then slice the tomato.', 'Toss with calamansi juice and serve fresh.']],
            ['name' => 'Ensaladang Labanos', 'type' => 'salad', 'main_ingredient' => 'radish', 'method' => 'no_cook', 'ingredients' => [['name' => 'radish', 'quantity' => '1', 'unit' => 'pc'], ['name' => 'tomatoes', 'quantity' => '1', 'unit' => 'pc'], ['name' => 'cane vinegar', 'quantity' => '2', 'unit' => 'tbsp']], 'steps' => ['Thinly slice the radish and tomato.', 'Toss with vinegar and a pinch of salt, then chill briefly.']],
            ['name' => 'Steamed Kalabasa', 'type' => 'vegetable', 'main_ingredient' => 'squash', 'method' => 'steam', 'ingredients' => [['name' => 'squash', 'quantity' => '400', 'unit' => 'g'], ['name' => 'garlic', 'quantity' => '2', 'unit' => 'cloves']], 'steps' => ['Cut the squash into serving pieces.', 'Steam until tender and finish with chopped garlic.']],
            ['name' => 'Steamed Okra', 'type' => 'vegetable', 'main_ingredient' => 'okra', 'method' => 'steam', 'ingredients' => [['name' => 'okra', 'quantity' => '250', 'unit' => 'g'], ['name' => 'calamansi', 'quantity' => '2', 'unit' => 'pcs']], 'steps' => ['Wash the okra and trim the stems.', 'Steam until tender and serve with calamansi.']],
            ['name' => 'Sabaw na Upo at Kamatis', 'type' => 'vegetable soup', 'main_ingredient' => 'upo', 'method' => 'boil', 'ingredients' => [['name' => 'upo', 'quantity' => '300', 'unit' => 'g'], ['name' => 'tomatoes', 'quantity' => '2', 'unit' => 'pcs'], ['name' => 'water', 'quantity' => '3', 'unit' => 'cups']], 'steps' => ['Peel and slice the upo; chop the tomatoes.', 'Simmer in water until the upo is tender and season lightly.']],
            ['name' => 'Nilagang Repolyo at Karot', 'type' => 'vegetable soup', 'main_ingredient' => 'cabbage', 'method' => 'boil', 'ingredients' => [['name' => 'cabbage', 'quantity' => '1/4', 'unit' => 'head'], ['name' => 'carrot', 'quantity' => '1', 'unit' => 'pc'], ['name' => 'water', 'quantity' => '3', 'unit' => 'cups']], 'steps' => ['Slice the cabbage and carrot.', 'Boil until tender and season lightly with salt.']],
            ['name' => 'Ginisang Repolyo', 'type' => 'vegetable', 'main_ingredient' => 'cabbage', 'method' => 'saute', 'ingredients' => [['name' => 'cabbage', 'quantity' => '1/2', 'unit' => 'head'], ['name' => 'garlic', 'quantity' => '3', 'unit' => 'cloves'], ['name' => 'water', 'quantity' => '2', 'unit' => 'tbsp']], 'steps' => ['Slice the cabbage and mince the garlic.', 'Soften the garlic in a pan, add cabbage and water, then cook until just tender.']],
            ['name' => 'Ginisang Ampalaya', 'type' => 'vegetable', 'main_ingredient' => 'ampalaya', 'method' => 'saute', 'ingredients' => [['name' => 'ampalaya', 'quantity' => '1', 'unit' => 'pc'], ['name' => 'onion', 'quantity' => '1/2', 'unit' => 'pc'], ['name' => 'tomatoes', 'quantity' => '1', 'unit' => 'pc']], 'steps' => ['Halve and thinly slice the ampalaya; rinse if desired.', 'Saute onion and tomato, add ampalaya, and cook until tender-crisp.']],
            ['name' => 'Inihaw na Talong', 'type' => 'vegetable', 'main_ingredient' => 'eggplant', 'method' => 'grill', 'ingredients' => [['name' => 'eggplant', 'quantity' => '2', 'unit' => 'pcs'], ['name' => 'tomatoes', 'quantity' => '1', 'unit' => 'pc']], 'steps' => ['Grill the eggplants until soft and lightly charred.', 'Peel, chop, and serve with sliced tomato.']],
        ];
        $preferredMethods = match ($mainMethod) {
            'grill', 'fry', 'saute' => ['boil', 'no_cook', 'steam'],
            'boil' => ['no_cook', 'steam', 'saute'],
            'no_cook' => ['steam', 'boil', 'saute'],
            'steam' => ['saute', 'no_cook', 'boil'],
            default => ['no_cook', 'steam', 'boil', 'saute'],
        };
        usort($dishes, fn (array $a, array $b) => array_search($a['method'], $preferredMethods, true) <=> array_search($b['method'], $preferredMethods, true));
        $suitable = array_values(array_filter($dishes, fn (array $dish) => $dish['method'] !== $mainMethod
            && ! collect($mainIngredients)->contains(fn ($name) => str_contains($name, $dish['main_ingredient']))));
        $chosen = collect($suitable)->first(fn (array $dish) => ! in_array($dish['name'], $avoidNames, true)) ?? ($suitable[0] ?? null);
        if ($chosen !== null) {
            unset($chosen['main_ingredient'], $chosen['method']);
            return $chosen;
        }
        return ['name' => 'Ensaladang Pipino at Kamatis', 'type' => 'salad', 'ingredients' => [['name' => 'cucumber', 'quantity' => '1', 'unit' => 'pc'], ['name' => 'tomatoes', 'quantity' => '2', 'unit' => 'pcs']], 'steps' => ['Wash and slice the vegetables.', 'Toss together and serve fresh.']];
    }
}
