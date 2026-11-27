<?php

namespace App\Services;

use App\Models\PantryItem;
use App\Models\Recipe;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Explainable "how healthy / what kind of meal is this" facts for a recipe.
 *
 * - health(): an A–E grade (0–100 points) from the per-serving nutrition stored on the
 *   recipe plus its ingredient list. Every point change has a plain-language reason the
 *   app shows the user. Null when the recipe has no nutrition (no guessing).
 *   Planning guidance only, not medical advice.
 * - tags():  the "What are you craving?" chips (quick, light, low_sugar = "Lower carb",
 *   kid_friendly = "Mild", comfort, use_it_up). The rules live here so the app only filters.
 * - expiringItems(): pantry items to use soon (for the "Use it up" chip).
 *
 * See docs/13-meal-planning-lifecycle.md ("Health score and cravings").
 */
class MealInsights
{
    public const TAGS = ['quick', 'light', 'low_sugar', 'kid_friendly', 'comfort', 'use_it_up'];

    /** Items expiring today or within the next 3 days count as "use it up" (same window as Home's "Use soon"). */
    public const EXPIRING_WITHIN_DAYS = 3;

    private const QUICK_MINUTES = 30;
    private const LIGHT_CALORIES = 350;
    private const LOWER_CARB_GRAMS = 30;
    private const SPICY_PATTERN = '/\b(chili|chilli|sili|siling|labuyo|jalapeno|jalapeño|cayenne|chili flakes)\b(?! leaves)/i';
    private const RAW_PATTERN = '/kinilaw|ceviche|sashimi|\braw\b/i';
    private const COMFORT_PATTERN = '/soup|stew|porridge|caldo|lugaw|goto|sinigang|tinola|nilaga|bulalo|kare-kare|caldereta|adobo|ginataan|ginataang|braise/i';

    public function __construct(private readonly LowSugarMealPolicy $lowSugar) {}

    /** True when the recipe carries per-serving nutrition to grade. */
    public function hasNutrition(Recipe $recipe): bool
    {
        return (float) ($recipe->calories ?? 0) > 0;
    }

    /**
     * @return array{grade: string, score: int, reasons: array<int, array{text: string, positive: bool}>}|null
     */
    public function health(Recipe $recipe): ?array
    {
        if (! $this->hasNutrition($recipe)) {
            return null;
        }
        $calories = (float) $recipe->calories;
        $protein = (float) ($recipe->protein ?? 0);
        $carbs = (float) ($recipe->carbs ?? 0);
        $fat = (float) ($recipe->fat ?? 0);
        $score = 50;
        $reasons = [];
        $add = function (int $points, string $text) use (&$score, &$reasons) {
            $score += $points;
            $reasons[] = ['text' => $text, 'positive' => $points > 0];
        };

        $vegetables = $this->vegetableCount($recipe);
        if ($vegetables >= 3) {
            $add(20, "{$vegetables} vegetables");
        } elseif ($vegetables >= 1) {
            $add(10, $vegetables === 1 ? '1 vegetable' : "{$vegetables} vegetables");
        } else {
            $add(-5, 'No vegetables');
        }

        $proteinPer100 = $protein / $calories * 100;
        if ($proteinPer100 >= 8) {
            $add(15, 'High protein');
        } elseif ($proteinPer100 >= 5) {
            $add(8, 'Good protein');
        }

        if ($calories <= self::LIGHT_CALORIES) {
            $add(10, 'Lighter meal ('.round($calories).' kcal)');
        } elseif ($calories > 600) {
            $add(-15, 'High calorie ('.round($calories).' kcal)');
        }

        $fatShare = $fat * 9 / $calories;
        if ($fatShare > 0.5) {
            $add(-15, 'High in fat');
        } elseif ($fatShare > 0.4) {
            $add(-5, 'Fairly high in fat');
        }

        if ($carbs * 4 / $calories > 0.6) {
            $add(-5, 'Mostly carbs');
        }

        if ($this->lowSugar->hasSugaryItems($recipe)) {
            $add(-10, 'Contains added sugar');
        }

        $score = max(0, min(100, $score));

        return ['grade' => $this->grade($score), 'score' => $score, 'reasons' => $reasons];
    }

    /** Health points for sorting; recipes without nutrition sort last. */
    public function healthScore(Recipe $recipe): int
    {
        return $this->health($recipe)['score'] ?? -1;
    }

    /**
     * @param  array<int, string>  $expiringNames  lower-case names from expiringItems()
     * @return array{tags: array<int, string>, uses_expiring: array<int, string>}
     */
    public function tags(Recipe $recipe, array $expiringNames = []): array
    {
        $names = $recipe->ingredients->pluck('name')->map(fn ($name) => strtolower((string) $name));
        $text = strtolower($recipe->name.' '.$recipe->description);
        $minutes = (int) $recipe->prep_time + (int) $recipe->cook_time;
        $hasNutrition = $this->hasNutrition($recipe);
        $tags = [];

        if ($minutes > 0 && $minutes <= self::QUICK_MINUTES) {
            $tags[] = 'quick';
        }
        if ($hasNutrition && (float) $recipe->calories <= self::LIGHT_CALORIES) {
            $tags[] = 'light';
        }
        // "Lower carb": needs real carb data; no sugary ingredient and at most 30 g carbs per serving.
        if ($hasNutrition && $recipe->carbs !== null && ! $this->lowSugar->hasSugaryItems($recipe) && (float) $recipe->carbs <= self::LOWER_CARB_GRAMS) {
            $tags[] = 'low_sugar';
        }
        // "Mild": not spicy, not raw, not hard. Not an allergen or age check (that is the household safety filter).
        $spicy = $names->contains(fn ($name) => preg_match(self::SPICY_PATTERN, $name)) || preg_match(self::SPICY_PATTERN, $text);
        if (! $spicy && ! preg_match(self::RAW_PATTERN, $text) && $recipe->difficulty !== 'hard') {
            $tags[] = 'kid_friendly';
        }
        if (preg_match(self::COMFORT_PATTERN, $text)) {
            $tags[] = 'comfort';
        }

        $uses = $expiringNames === [] ? [] : $recipe->ingredients
            ->pluck('name')
            ->filter(fn ($name) => $this->matchesAny(strtolower((string) $name), $expiringNames))
            ->values()
            ->all();
        if ($uses !== []) {
            $tags[] = 'use_it_up';
        }

        return ['tags' => $tags, 'uses_expiring' => $uses];
    }

    /**
     * Usable pantry items that expire today or in the next 3 days, soonest first.
     *
     * @return array<int, array{name: string, expiry_date: string, days_left: int}>
     */
    public function expiringItems(Collection $pantry, ?CarbonImmutable $today = null): array
    {
        $today ??= CarbonImmutable::today();

        return $pantry
            // Staples ("always have") are never "use it up" items.
            ->filter(fn (PantryItem $item) => ! $item->is_staple && $item->expiry_date !== null && in_array($item->freshness_status, ['fresh', 'review', null], true))
            ->map(fn (PantryItem $item) => [
                'name' => $item->name,
                'expiry_date' => $item->expiry_date->toDateString(),
                'days_left' => (int) $today->diffInDays(CarbonImmutable::parse($item->expiry_date->toDateString()), false),
            ])
            ->filter(fn (array $item) => $item['days_left'] >= 0 && $item['days_left'] <= self::EXPIRING_WITHIN_DAYS)
            ->sortBy('days_left')
            ->unique(fn (array $item) => strtolower($item['name']))
            ->values()
            ->all();
    }

    private function vegetableCount(Recipe $recipe): int
    {
        return $recipe->ingredients
            ->pluck('name')
            ->map(fn ($name) => strtolower((string) $name))
            ->filter(fn ($name) => preg_match(LowSugarMealPolicy::VEGETABLE_PATTERN, $name))
            ->unique()
            ->count();
    }

    /**
     * Whole-word match either way, with simple plurals: pantry "spinach" matches "spinach leaves",
     * pantry "egg" does not match "eggplant", "oil" does not match "boiled".
     */
    private function matchesAny(string $ingredient, array $pantryNames): bool
    {
        foreach ($pantryNames as $name) {
            if ($name !== '' && ($this->containsWord($ingredient, $name) || $this->containsWord($name, $ingredient))) {
                return true;
            }
        }

        return false;
    }

    private function containsWord(string $haystack, string $phrase): bool
    {
        $singular = preg_replace('/(es|s)$/', '', $phrase);

        return (bool) preg_match('/\b'.preg_quote($singular, '/').'(?:e?s)?\b/', $haystack);
    }

    private function grade(int $score): string
    {
        return match (true) {
            $score >= 80 => 'A',
            $score >= 65 => 'B',
            $score >= 50 => 'C',
            $score >= 35 => 'D',
            default => 'E',
        };
    }
}
