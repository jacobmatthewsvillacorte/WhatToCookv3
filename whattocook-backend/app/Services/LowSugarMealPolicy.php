<?php

namespace App\Services;

use App\Models\Recipe;
use Illuminate\Support\Collection;

/**
 * The single source of truth for low-sugar / diabetic meal planning
 * (feature by Josh, consolidated here so controllers and the ranker agree).
 *
 * A diner is low-sugar when their `health_conditions` list contains "diabetic" or
 * "low_sugar" (the family page's picker writes those values). There is deliberately
 * no separate column: one list, one privacy flag (`visible_to_family.health_conditions`).
 *
 * Planning support only, not medical advice; see docs/13-meal-planning-lifecycle.md.
 */
class LowSugarMealPolicy
{
    /** Ingredients that make a dish unsuitable for a low-sugar diner ("sugar-free" / "sugar free" items are allowed). */
    public const SUGARY_PATTERN = '/(?<!free )\b(sugar|honey|syrup|sweetened|condensed milk|soft drink|soda|dessert|cake|candy|sweet and sour|sweet chili|teriyaki|ketchup|barbecue sauce|bbq sauce)\b(?![- ]?free)/i';

    private const PROTEIN_PATTERN = '/chicken|pork|beef|oxtail|fish|bangus|tilapia|salmon|tuna|shrimp|egg|tofu|beans|mung|lentil/';
    /** Also used by MealInsights to count vegetables for the health score. */
    /** Whole words only (+ simple plurals); tomato sauce/paste and ketchup are condiments, not vegetables. */
    public const VEGETABLE_PATTERN = '/\b(kangkong|spinach|papaya|radish|labanos|eggplant|string bean|green bean|tomato(?!e?s? (?:sauce|paste))|carrot|cabbage|cauliflower|snow pea|squash|kalabasa|malunggay|taro leaves|broccoli|ampalaya|pechay|bok choy|okra|chayote|sayote|upo|sitaw|bell pepper|bean sprout|chili leaves|mushroom|celery|lettuce|cucumber|banana blossom|bamboo shoot)(?:e?s)?\b/';
    private const STAPLE_CARB_PATTERN = '/\brice\b|noodle|pasta|pandesal|bread|potato|corn|sweet potato|\bbanana\b(?! blossom)/';
    public const LEAFY_VEGETABLE_PATTERN = '/kangkong|spinach|cabbage|cauliflower|eggplant|string beans|ampalaya|pechay|malunggay|broccoli/';

    /** Carb-side labels per choice: [regular portion, lower portion for a low-sugar diner]. */
    private const CARB_LABELS = [
        'white_rice' => ['1 cup steamed rice', '1/2 cup steamed brown rice'],
        'brown_rice' => ['1 cup steamed brown rice', '1/2 cup steamed brown rice'],
        'quinoa' => ['1 cup cooked quinoa', '1/2 cup cooked quinoa'],
        'sweet_potato' => ['1 medium kamote', '1/2 medium kamote'],
        'potato' => ['1 medium potato', '1/2 medium potato'],
        'corn' => ['1 ear of corn', '1/2 ear of corn'],
    ];

    /** Works for household diner profiles and personal profiles (both have health_conditions). */
    public function isLowSugarProfile(?object $profile): bool
    {
        return collect($profile?->health_conditions ?? [])
            ->map(fn ($value) => strtolower(trim((string) $value)))
            ->contains(fn ($value) => in_array($value, ['diabetic', 'low_sugar', 'low sugar'], true) || str_contains($value, 'diabet'));
    }

    public function hasLowSugarDiner(iterable $profiles): bool
    {
        return collect($profiles)->filter()->contains(fn ($profile) => $this->isLowSugarProfile($profile));
    }

    public function isSugaryText(string $text): bool
    {
        return (bool) preg_match(self::SUGARY_PATTERN, $text);
    }

    public function hasSugaryItems(Recipe $recipe): bool
    {
        return $recipe->ingredients->pluck('name')->push($recipe->name)
            ->contains(fn ($name) => $this->isSugaryText((string) $name));
    }

    public function hasProtein(Recipe $recipe): bool
    {
        return $recipe->ingredients->pluck('name')->contains(fn ($name) => preg_match(self::PROTEIN_PATTERN, strtolower((string) $name)));
    }

    public function hasVegetable(Recipe $recipe): bool
    {
        return $recipe->ingredients->pluck('name')->contains(fn ($name) => preg_match(self::VEGETABLE_PATTERN, strtolower((string) $name)));
    }

    /** A balanced plate for a low-sugar diner: protein + vegetables, without a staple carb in the dish itself. */
    public function hasProteinAndVegetables(Recipe $recipe): bool
    {
        $names = $recipe->ingredients->pluck('name')->map(fn ($name) => strtolower((string) $name));

        return $names->contains(fn ($name) => preg_match(self::PROTEIN_PATTERN, $name))
            && $names->contains(fn ($name) => preg_match(self::VEGETABLE_PATTERN, $name))
            && ! $names->contains(fn ($name) => preg_match(self::STAPLE_CARB_PATTERN, $name));
    }

    /**
     * Recipe filter for a set of diners: a low-sugar diner gets no sugary dishes and only
     * protein + vegetable dishes; everyone else keeps the full recipe set.
     */
    public function allows(Recipe $recipe, bool $lowSugarDiner): bool
    {
        return ! $lowSugarDiner || ($this->hasProteinAndVegetables($recipe) && ! $this->hasSugaryItems($recipe));
    }

    /** Optional carb side for a family meal, with a smaller, diabetic-friendly portion per low-sugar diner. */
    public function carbSide(Collection $profiles, string $choice = 'white_rice'): array
    {
        [$regular, $lower] = self::CARB_LABELS[$choice] ?? self::CARB_LABELS['white_rice'];

        return [
            'default' => $regular,
            'optional' => true,
            'per_member' => $profiles->map(function ($profile) use ($regular, $lower) {
                $restricted = $this->isLowSugarProfile($profile);

                return [
                    'member_profile_id' => $profile->id,
                    'member' => $profile->name,
                    'carb' => $restricted ? $lower.' or skip and add extra vegetables' : $regular,
                    'optional' => true,
                    'diabetic_friendly' => $restricted,
                    'included' => true,
                ];
            })->values()->all(),
        ];
    }

    public function diabeticFriendlyNote(iterable $profiles): ?string
    {
        return $this->hasLowSugarDiner($profiles)
            ? 'Meals are filtered to avoid obvious sugary ingredients. Carb suggestions are general options, not medical advice; follow your care team’s guidance.'
            : null;
    }
}
