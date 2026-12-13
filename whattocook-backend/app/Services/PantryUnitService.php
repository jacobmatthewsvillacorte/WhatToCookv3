<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;

class PantryUnitService
{
    private const PANTRY_COMMON_UNITS = [
        'pieces', 'pcs', 'cans', 'packs', 'bottles', 'boxes', 'kg', 'g', 'ml',
        'litre', 'cup', 'tbsp', 'tsp', 'cloves', 'thumb', 'head', 'bunch',
    ];

    private const UNIT_ALIASES = [
        'g' => 'g', 'gram' => 'g', 'grams' => 'g',
        'kg' => 'kg', 'kilo' => 'kg', 'kilos' => 'kg', 'kilogram' => 'kg', 'kilograms' => 'kg',
        'l' => 'l', 'liter' => 'l', 'liters' => 'l', 'litre' => 'l', 'litres' => 'l',
        'ml' => 'ml', 'milliliter' => 'ml', 'milliliters' => 'ml', 'millilitre' => 'ml', 'millilitres' => 'ml',
        'piece' => 'pieces', 'pieces' => 'pieces', 'pc' => 'pieces', 'pcs' => 'pieces',
        'piraso' => 'pieces', 'pirasos' => 'pieces', 'item' => 'pieces', 'items' => 'pieces',
        'can' => 'cans', 'cans' => 'cans', 'lata' => 'cans', 'latas' => 'cans',
        'pack' => 'packs', 'packs' => 'packs', 'packet' => 'packs', 'packets' => 'packs',
        'package' => 'packs', 'packages' => 'packs', 'sachet' => 'packs', 'sachets' => 'packs', 'pakete' => 'packs',
        'bottle' => 'bottles', 'bottles' => 'bottles', 'botelya' => 'bottles', 'botelyas' => 'bottles',
        'box' => 'boxes', 'boxes' => 'boxes', 'kahon' => 'boxes', 'kahons' => 'boxes',
        'cup' => 'cup', 'cups' => 'cup', 'c' => 'cup',
        'tbsp' => 'tbsp', 'tablespoon' => 'tbsp', 'tablespoons' => 'tbsp',
        'tsp' => 'tsp', 'teaspoon' => 'tsp', 'teaspoons' => 'tsp',
        'clove' => 'cloves', 'cloves' => 'cloves',
        'thumb' => 'thumb', 'thumbs' => 'thumb',
        'head' => 'head', 'heads' => 'head',
        'bunch' => 'bunch', 'bunches' => 'bunch',
        'bundle' => 'bundle', 'bundles' => 'bundle',
        'stalk' => 'stalks', 'stalks' => 'stalks',
    ];

    public function normalise(?string $unit): ?string
    {
        $unit = strtolower(trim((string) $unit));

        return $unit === '' ? '' : (self::UNIT_ALIASES[$unit] ?? null);
    }

    public function normaliseForPantry(?string $unit): ?string
    {
        $value = strtolower(trim((string) $unit));
        if (in_array($value, self::PANTRY_COMMON_UNITS, true)) {
            return $value;
        }

        $normalised = $this->normalise($value);
        if ($normalised === null || $normalised === '') {
            return $normalised;
        }

        return $normalised === 'l' ? 'litre' : $normalised;
    }

    public function requireSupportedForPantry(?string $unit): string
    {
        $normalised = $this->normaliseForPantry($unit);
        if ($normalised === null || $normalised === '') {
            throw ValidationException::withMessages([
                'unit' => ['Choose a unit from the supported list.'],
            ]);
        }

        return $normalised;
    }
}
