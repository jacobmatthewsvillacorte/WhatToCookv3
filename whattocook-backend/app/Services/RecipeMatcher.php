<?php

namespace App\Services;

use App\Models\PantryItem;
use App\Models\IngredientPackageConversion;
use App\Models\Recipe;
use Illuminate\Support\Collection;

class RecipeMatcher
{
    public function __construct(private readonly SubstituteService $substitutes = new SubstituteService()) {}

    /**
     * One row per ingredient with a single status the UI can show:
     * ready | low_stock | missing | needs_review (staples count as ready).
     */
    public function withStatus(array $match): Collection
    {
        $source = $match['ingredients'] ?? $match['available_ingredients']->concat($match['missing_ingredients']);

        return collect($source)->map(function (array $ingredient) {
            $status = ($ingredient['is_staple'] ?? false)
                ? 'ready' // staples ("always have") are ready even without a measurable quantity
                : (($ingredient['needs_review'] ?? false) || $ingredient['required_quantity'] === null
                    ? 'needs_review'
                    : ($ingredient['sufficient'] ? 'ready' : ($ingredient['available'] ? 'low_stock' : 'missing')));

            return $ingredient + ['status' => $status];
        })->values();
    }

    /**
     * @param  Collection<int, string>|null  $blockedTerms  The allergy / diet terms of everyone eating. Swap suggestions
     *                                                     are only produced when this is given, so they are always
     *                                                     filtered for the people they are shown to.
     */
    public function match(Recipe $recipe, Collection $pantry, int|float|null $plannedServings = null, ?Collection $blockedTerms = null): array
    {
        $scale = $plannedServings === null ? 1.0 : $plannedServings / max(1, (int) ($recipe->servings ?: 1));
        // Alternatives (rows flagged is_substitute) are optional extras: never required, never shopped for, never deducted.
        $ingredients = $recipe->ingredients->reject(fn ($ingredient) => $ingredient->is_substitute)->map(function ($ingredient) use ($pantry, $scale, $blockedTerms) {
            $required = ($this->number($ingredient->quantity) ?? null);
            $required = $required === null ? null : round($required * $scale, 3);
            $availability = $this->availabilityFor($ingredient->name, $ingredient->unit, $pantry);
            $hasStock = $availability['has_stock'];
            $inStock = $availability['quantity'];
            $isStaple = $availability['is_staple'];
            // We recognise the ingredient, but packs cannot be compared safely
            // with grams (or kg with pieces) without a package weight/count.
            $needsReview = ! $isStaple && $hasStock && $required !== null && ! $availability['has_compatible_unit'];
            // A recipe without a measurable quantity is considered covered when the ingredient exists;
            // a staple ("always have") is always covered.
            $sufficient = $isStaple || ($hasStock && ! $needsReview && ($required === null || $inStock >= $required));
            $shortfall = $isStaple ? 0 : ($required === null || $needsReview ? null : max(0, round($required - $inStock, 3)));
            // Only worth working out for something we are missing, and only for the people who are eating.
            $swaps = $blockedTerms !== null && ! $sufficient
                ? $this->substitutes->optionsFor($ingredient->name, $required, $ingredient->unit, $pantry, $blockedTerms)
                : [];

            return [
                'name' => $ingredient->name,
                'quantity' => $ingredient->quantity,
                'required_quantity' => $required,
                'unit' => $ingredient->unit,
                'available' => $hasStock,
                'sufficient' => $sufficient,
                'pantry_quantity' => $hasStock ? $inStock : null,
                'missing_quantity' => $shortfall,
                'needs_review' => $needsReview,
                'is_staple' => $isStaple,
                'pantry_units' => $availability['pantry_units'],
                'package_items' => $availability['package_items'],
                'substitutes' => array_column($swaps, 'name'),
                'substitute_options' => $swaps,
            ];
        });

        $matched = $ingredients->where('sufficient', true)->count();
        $total = $ingredients->count();

        return [
            'recipe' => $recipe,
            'match_percentage' => $total ? (int) round(($matched / $total) * 100) : 0,
            'ingredients' => $ingredients->values(),
            'available_ingredients' => $ingredients->where('sufficient', true)->values(),
            'needs_review_ingredients' => $ingredients->where('needs_review', true)->values(),
            'missing_ingredients' => $ingredients->where('sufficient', false)->where('needs_review', false)->values(),
        ];
    }

    /** Returns stock in the recipe ingredient's unit for plan preview and cooking preflight. */
    public function availabilityFor(string $ingredientName, ?string $unit, Collection $pantry): array
    {
        // A staple lot only ever stands for its own ingredient: it is never pooled into a loosely
        // matched one (1000 ml "oil" must not make "sesame oil" look ready, since cooking never
        // deducts staples and would then fail with "Not enough").
        $matchingItems = array_values(array_filter(
            $this->matchingLots($ingredientName, $pantry),
            fn (PantryItem $item) => ! $item->is_staple || $this->sameIngredient($item->name, $ingredientName),
        ));
        $compatibleItems = array_values(array_filter(
            $matchingItems,
            fn (PantryItem $item) => $this->unitsAreCompatible($unit, $item->unit) || $this->packageConversionFor($item, $unit) !== null,
        ));
        $quantity = 0.0;
        foreach ($compatibleItems as $item) {
            $quantity += $this->quantityInUnit($item, $unit);
        }

        $packageItems = [];
        $units = [];
        foreach ($matchingItems as $item) {
            if ($item->unit) {
                $units[$item->unit] = $item->unit;
            }
            if (! $this->unitsAreCompatible($unit, $item->unit)) {
                $packageItems[] = ['id' => $item->id, 'name' => $item->name, 'quantity' => $item->quantity_value, 'unit' => $item->unit];
            }
        }

        return [
            // A staple lot ("always have") covers the ingredient regardless of quantity or unit, but only
            // when it is the same ingredient: the fuzzy word-overlap match would let "fish sauce" cover
            // "fresh fish" or "oil" cover "sesame oil".
            'is_staple' => array_filter($matchingItems, fn (PantryItem $item) => (bool) $item->is_staple) !== [],
            'has_stock' => $matchingItems !== [],
            'quantity' => $quantity,
            'has_compatible_unit' => $compatibleItems !== [],
            'pantry_units' => array_values($units),
            'package_items' => $packageItems,
        ];
    }

    private const PREP_WORDS = ['minced', 'chopped', 'crushed', 'sliced', 'diced', 'ground', 'fresh', 'dried', 'grated', 'peeled', 'whole', 'large', 'small', 'medium', 'clove', 'cloves', 'of', 'pinch', 'piece', 'pieces', 'to', 'taste'];

    /** Same ingredient for staple purposes: equal after dropping preparation words and plurals. */
    public function sameIngredient(string $a, string $b): bool
    {
        return $this->ingredientCore($a) !== '' && $this->ingredientCore($a) === $this->ingredientCore($b);
    }

    private function ingredientCore(string $name): string
    {
        $words = array_filter(explode(' ', preg_replace('/[^a-z ]/', ' ', $this->normalise($name)) ?? ''), fn ($word) => $word !== '' && ! in_array($word, self::PREP_WORDS, true));

        return implode(' ', array_map(fn (string $word) => match (true) {
            in_array($word, ['leaves', 'loaves', 'halves'], true) => substr($word, 0, -3).'f', // leaves -> leaf (not olives)
            str_ends_with($word, 'oes') => substr($word, 0, -2),               // tomatoes -> tomato
            strlen($word) > 3 && str_ends_with($word, 's') && ! str_ends_with($word, 'ss') => substr($word, 0, -1),
            default => $word,
        }, $words));
    }

    /**
     * Pantry lots whose name matches the ingredient. The pantry is indexed once
     * (normalised name + word list as plain arrays) because this runs for every
     * recipe ingredient x every pantry row; Eloquent attribute access and
     * collection closures in that inner loop were the dominant latency cost.
     *
     * @return array<int, PantryItem>
     */
    private function matchingLots(string $ingredientName, Collection $pantry): array
    {
        $key = $this->normalise($ingredientName);
        $keyWords = $this->nameWords($key);
        // A word that says what KIND of product it is ("sauce", "powder", "broth") never links two different foods:
        // "fish" is not "fish sauce", and "soy sauce" is not "fish sauce" just because both are sauces.
        $words = array_filter($keyWords, fn (string $word) => strlen($word) > 2 && ! in_array($word, self::PRODUCT_WORDS, true));
        $keyKinds = $this->productKinds($keyWords);
        $matches = [];
        foreach ($this->indexPantry($pantry) as [$item, $name, $nameWords]) {
            if ($this->productKinds($nameWords) !== $keyKinds) {
                continue;
            }
            if ($key === $name || str_contains($key, $name) || str_contains($name, $key) || array_intersect($words, $nameWords) !== []) {
                $matches[] = $item;
            }
        }

        return $matches;
    }

    /** Words that name a kind of product rather than the food itself. */
    // ("cubes" and "juice" are left out on purpose: "beef cubes" are cut meat and "lemon juice" is just lemon.)
    private const PRODUCT_WORDS = ['sauce', 'paste', 'powder', 'broth', 'stock', 'bouillon', 'syrup', 'starch', 'flour', 'ketchup'];

    /** The words of a name, ignoring punctuation ("Soy sauce, 1L" has the words soy, sauce and 1L). */
    private function nameWords(string $name): array
    {
        return preg_split('/[^\p{L}\p{N}]+/u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /** The product-kind words in a name, sorted, so two names can be compared ("fish" has none, "fish sauce" has "sauce"). */
    private function productKinds(array $words): array
    {
        // "chicken stock" and "chicken broth" are the same kind of product.
        $kinds = array_values(array_unique(array_map(fn (string $word) => $word === 'stock' ? 'broth' : $word, array_intersect($words, self::PRODUCT_WORDS))));
        sort($kinds);

        return $kinds;
    }

    /** @var array<int, array{0: Collection, 1: int, 2: array}> Pantry indexes keyed by collection object id. */
    private array $pantryIndexes = [];

    private function indexPantry(Collection $pantry): array
    {
        $id = spl_object_id($pantry);
        $cached = $this->pantryIndexes[$id] ?? null;
        // Re-index if this id now belongs to a different or changed collection.
        if ($cached === null || $cached[0] !== $pantry || $cached[1] !== $pantry->count()) {
            $rows = [];
            foreach ($pantry as $item) {
                $name = $this->normalise((string) $item->name);
                $rows[] = [$item, $name, $this->nameWords($name)];
            }
            $cached = $this->pantryIndexes[$id] = [$pantry, $pantry->count(), $rows];
        }

        return $cached[2];
    }

    /**
     * Returns pantry lots that can cover a recipe ingredient in the requested
     * unit. Keeping this public lets cooking deduct the same stock that the
     * preflight matcher reported, including split lots and kg/g conversions.
     */
    public function matchingPantryItemsFor(string $ingredientName, ?string $unit, Collection $pantry): Collection
    {
        return collect($this->matchingLots($ingredientName, $pantry))
            ->reject(fn (PantryItem $item) => (bool) $item->is_staple) // staples are never deducted
            ->filter(fn (PantryItem $item) => $this->unitsAreCompatible($unit, $item->unit) || $this->packageConversionFor($item, $unit) !== null)
            ->values();
    }

    /** Convert a pantry item's quantity into the requested recipe unit. */
    public function quantityInUnit(PantryItem $item, ?string $unit): float
    {
        if ($conversion = $this->packageConversionFor($item, $unit)) {
            return $this->convertQuantity((float) ($item->quantity_value ?? $this->number($item->quantity) ?? 0) * (float) $conversion->amount_per_package, $conversion->amount_unit, $unit);
        }
        return $this->convertQuantity(
            (float) ($item->quantity_value ?? $this->number($item->quantity) ?? 0),
            $item->unit,
            $unit,
        );
    }

    /** Convert a recipe amount back to the pantry item's stored unit for deduction. */
    public function quantityFromUnit(float $quantity, ?string $fromUnit, PantryItem $item): float
    {
        if ($conversion = $this->packageConversionFor($item, $fromUnit)) {
            $inConversionUnit = $this->convertQuantity($quantity, $fromUnit, $conversion->amount_unit);
            return $inConversionUnit / (float) $conversion->amount_per_package;
        }
        return $this->convertQuantity($quantity, $fromUnit, $item->unit);
    }

    /**
     * Convert a quantity between compatible units. Callers use this only after
     * matchingPantryItemsFor has confirmed the units are compatible.
     */
    public function convertQuantity(float $quantity, ?string $fromUnit, ?string $toUnit): float
    {
        if (! $fromUnit || ! $toUnit || $this->normalise($fromUnit) === $this->normalise($toUnit)) {
            return $quantity;
        }
        $from = $this->unitFactor($fromUnit);
        $to = $this->unitFactor($toUnit);

        return $from !== null && $to !== null ? $quantity * ($from / $to) : $quantity;
    }

    /** @var array<string, string> Memo: matching normalises the same few names thousands of times per request. */
    private array $normalised = [];

    private function normalise(string $name): string
    {
        return $this->normalised[$name] ??= strtolower(trim(preg_replace('/\s+/', ' ', $name)));
    }

    private function number(null|string|int|float $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_numeric($value)) {
            return (float) $value;
        }
        $value = trim((string) $value);
        if (preg_match('/^(\d+(?:\.\d+)?)\s*\/\s*(\d+(?:\.\d+)?)$/', $value, $match)) {
            return (float) $match[1] / (float) $match[2];
        }
        if (preg_match('/^(\d+(?:\.\d+)?)\s+(\d+)\s*\/\s*(\d+)$/', $value, $match)) {
            return (float) $match[1] + ((float) $match[2] / (float) $match[3]);
        }

        return preg_match('/\d+(?:\.\d+)?/', $value, $match) ? (float) $match[0] : null;
    }

    private function unitsAreCompatible(?string $recipeUnit, ?string $pantryUnit): bool
    {
        if (! $recipeUnit || ! $pantryUnit) {
            return ! $recipeUnit && ! $pantryUnit;
        }

        return $this->unitGroup($recipeUnit) === $this->unitGroup($pantryUnit);
    }

    /** Package conversions already loaded by this instance, keyed by scope|ingredient|package unit. */
    private array $conversionCache = [];

    private function packageConversionFor(PantryItem $item, ?string $recipeUnit): ?IngredientPackageConversion
    {
        if (! $recipeUnit || $this->unitsAreCompatible($recipeUnit, $item->unit)) return null;

        // One query per (scope, ingredient, package unit) per request instead of
        // one per pantry item per recipe ingredient.
        $key = implode('|', [$item->user_id, $item->family_id, $this->normalise($item->name), $this->normalise((string) $item->unit)]);
        $this->conversionCache[$key] ??= IngredientPackageConversion::query()
            ->where('user_id', $item->user_id)
            ->where('family_id', $item->family_id)
            ->where('ingredient_name', $this->normalise($item->name))
            ->where('package_unit', $this->normalise((string) $item->unit))
            ->get();

        return $this->conversionCache[$key]
            ->first(fn (IngredientPackageConversion $conversion) => $this->unitsAreCompatible($recipeUnit, $conversion->amount_unit));
    }

    private function unitGroup(string $unit): string
    {
        $unit = $this->normalise($unit);
        if (in_array($unit, ['g', 'gram', 'grams', 'kg', 'kilogram', 'kilograms'], true)) {
            return 'weight';
        }
        if (in_array($unit, ['ml', 'millilitre', 'millilitres', 'milliliter', 'milliliters', 'l', 'litre', 'litres', 'liter', 'liters'], true)) {
            return 'volume';
        }
        if (in_array($unit, ['cup', 'cups', 'c', 'tbsp', 'tablespoon', 'tablespoons', 'tsp', 'teaspoon', 'teaspoons'], true)) {
            return 'volume';
        }
        if (in_array($unit, ['pc', 'pcs', 'piece', 'pieces', 'item', 'items'], true)) {
            return 'count';
        }

        return $unit;
    }

    private function unitFactor(string $unit): ?float
    {
        return match ($this->normalise($unit)) {
            'kg', 'kilogram', 'kilograms', 'l', 'litre', 'litres', 'liter', 'liters' => 1000,
            'g', 'gram', 'grams', 'ml', 'millilitre', 'millilitres', 'milliliter', 'milliliters' => 1,
            'cup', 'cups', 'c' => 240,
            'tbsp', 'tablespoon', 'tablespoons' => 15,
            'tsp', 'teaspoon', 'teaspoons' => 5,
            default => null,
        };
    }
}
