<?php

namespace App\Services;

use App\Models\HouseholdProfile;
use App\Models\Profile;
use Illuminate\Support\Collection;

/**
 * Suggests swaps for a recipe ingredient (see config/substitutes.php).
 *
 * Safety first: a swap is never offered when its name, or anything it is made from, is something a diner avoids
 * (allergy or diet, same vocabulary as FoodSafetyTaxonomy). Then pantry swaps come first, and the amount is
 * converted from the original quantity. Amounts are approximate hints, never exact.
 */
class SubstituteService
{
    /** Words that describe preparation, not the ingredient itself ("minced garlic" is still "garlic"). */
    private const PREP_WORDS = ['minced', 'chopped', 'crushed', 'sliced', 'diced', 'fresh', 'large', 'small', 'medium', 'ripe', 'clove', 'cloves', 'of', 'whole'];

    public function __construct(private readonly FoodSafetyTaxonomy $safety = new FoodSafetyTaxonomy()) {}

    /**
     * @param  Collection<int, string>  $blockedTerms  Allergy / diet terms of everyone eating (FoodSafetyTaxonomy::blockedTerms).
     * @param  Collection<int, object>  $pantry  PantryItem rows (name is all that is read).
     * @return array<int, array{name: string, amount: float|null, unit: string|null, note: string, in_pantry: bool, pantry_name: string|null, approximate: bool}>
     */
    public function optionsFor(string $ingredientName, int|float|null $requiredQuantity, ?string $unit, Collection $pantry, Collection $blockedTerms): array
    {
        $group = $this->groupFor($ingredientName);
        if ($group === null) {
            return [];
        }

        $original = $this->normalise($ingredientName);
        // Exact same ingredient only: "chicken broth cubes" is not "chicken", "garlic salt" is not "salt".
        $pantryNames = $pantry->mapWithKeys(fn ($item) => [$this->pantryCore((string) $item->name) => $this->normalise((string) $item->name)])->filter(fn ($name, $core) => $core !== '');
        $options = [];
        foreach ($group['options'] as $order => $option) {
            // Never suggest the ingredient itself, or something already named in it ("white vinegar" for "white vinegar").
            if ($this->safety->containsTerm($original, $option['name'])) {
                continue;
            }
            if ($this->conflicts($option, $blockedTerms)) {
                continue;
            }
            $pantryName = $pantryNames->get($this->pantryCore($option['name'])); // same rules on both sides ("Fresh Milk" = "fresh milk")
            $options[] = [
                'name' => $option['name'],
                'amount' => $option['ratio'] !== null && $requiredQuantity !== null ? round((float) $requiredQuantity * (float) $option['ratio'], 3) : null,
                'unit' => $option['ratio'] !== null && $requiredQuantity !== null ? $unit : null,
                'note' => $option['note'],
                'in_pantry' => $pantryName !== null,
                'pantry_name' => $pantryName,
                'approximate' => true,
                'order' => $order,
            ];
        }

        // Swaps you already have come first; otherwise keep the catalog's preferred order.
        usort($options, fn (array $a, array $b) => [! $a['in_pantry'], $a['order']] <=> [! $b['in_pantry'], $b['order']]);

        return array_map(function (array $option) {
            unset($option['order']);

            return $option;
        }, $options);
    }

    /**
     * Allergy and diet terms of everyone who will eat: the named diners (or the whole household when none are named)
     * for a family meal, or the person themself for a personal one. This is a hard safety rule, so household privacy
     * settings do not hide a profile from it.
     *
     * @param  array<int, int>|null  $dinerIds
     * @return Collection<int, string>
     */
    public function blockedTermsFor(int $userId, ?int $familyId, ?array $dinerIds = null): Collection
    {
        $profiles = $familyId
            ? HouseholdProfile::selectableForFamily($familyId)
                ->when($dinerIds, fn ($query) => $query->whereIn('id', $dinerIds))
                ->get()
            : collect([Profile::where('user_id', $userId)->first()]);

        return $this->safety->blockedTerms($profiles);
    }

    /** @return array{match: array<int, string>, options: array<int, array>, exact?: bool}|null */
    private function groupFor(string $ingredientName): ?array
    {
        $name = $this->normalise($ingredientName);
        $core = $this->singular(implode(' ', array_diff(explode(' ', $name), self::PREP_WORDS)));
        $best = null;
        $bestLength = 0;
        foreach (config('substitutes', []) as $group) {
            if (array_filter($group['exclude'] ?? [], fn (string $word) => $this->safety->containsTerm($name, $word))) {
                continue;
            }
            foreach ($group['match'] as $term) {
                $hit = ($group['exact'] ?? false)
                    ? $core === $term
                    : $this->safety->containsTerm($name, $term);
                if ($hit && strlen($term) > $bestLength) {
                    $best = $group;
                    $bestLength = strlen($term);
                }
            }
        }

        return $best;
    }

    /** True when the swap's name, or something it is made from, is avoided by a diner. */
    private function conflicts(array $option, Collection $blockedTerms): bool
    {
        // Compare in one spelling: "oats" = "oat", "tomatoes" = "tomato", "soya" = "soy", on both sides.
        $freeOf = array_map($this->canonical(...), $option['free_of'] ?? []);
        $name = $this->canonical($option['name']);
        $tags = array_map($this->canonical(...), $option['contains'] ?? []);
        foreach ($blockedTerms as $term) {
            $term = $this->canonical((string) $term);
            // "oat milk" is not milk: its name only counts against a diner when the word is not one it is free of.
            $words = in_array($term, $freeOf, true) ? $tags : array_merge([$name], $tags);
            foreach ($words as $word) {
                if ($this->safety->containsTerm($word, $term) || $this->safety->containsTerm($term, $word)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Lower case, each word singular, "soya" written as "soy". */
    private function canonical(string $value): string
    {
        $words = explode(' ', $this->normalise($value));

        // The same food under another name: soya/soybean = soy, flaxseed/linseed = flax.
        $same = ['soya' => 'soy', 'soybean' => 'soy', 'flaxseed' => 'flax', 'linseed' => 'flax'];

        return implode(' ', array_map(function (string $word) use ($same) {
            $word = $this->singular($word);

            return $same[$word] ?? $word;
        }, array_filter($words, fn ($word) => $word !== '')));
    }

    /** "Coconut aminos (bottle)" is the pantry's "coconut aminos": same name once brackets and preparation words go. */
    private function pantryCore(string $name): string
    {
        $name = preg_replace('/\([^)]*\)/', ' ', $name) ?? $name;

        return $this->canonical(implode(' ', array_diff(explode(' ', $this->normalise($name)), self::PREP_WORDS)));
    }

    private function normalise(string $value): string
    {
        return trim(preg_replace('/\s+/', ' ', mb_strtolower($value)) ?? '');
    }

    private function singular(string $name): string
    {
        if (str_ends_with($name, 'oes')) {
            return substr($name, 0, -2); // tomatoes -> tomato
        }

        return strlen($name) > 3 && str_ends_with($name, 's') && ! str_ends_with($name, 'ss') ? substr($name, 0, -1) : $name;
    }
}
