<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Pantry staples need catalogue entries so they can be saved by name. Older databases may lack
 * some of them. Inserts a row only when no catalogue row already has that name as its canonical
 * name or as an alias (e.g. "oil" already covers "cooking oil"); existing rows are never changed.
 */
return new class extends Migration
{
    private const ROWS = [
        ['oil', ['Cooking oil', 'mantika', 'vegetable oil', 'olive oil'], 'seasoning', ['ml', 'tbsp', 'tsp']],
        ['vinegar', ['suka'], 'seasoning', ['ml', 'tbsp']],
        ['black pepper', ['pepper', 'paminta', 'peppercorns'], 'seasoning', ['g', 'tsp']],
        ['fish sauce', ['patis'], 'seasoning', ['ml', 'tbsp']],
        ['ginger', ['luya'], 'produce', ['thumb', 'g']],
        ['bay leaves', ['laurel', 'bay leaf'], 'seasoning', ['pcs']],
    ];

    public function up(): void
    {
        $known = [];
        foreach (DB::table('ingredient_catalog')->get(['canonical_name', 'aliases']) as $row) {
            $known[strtolower(trim($row->canonical_name))] = true;
            foreach (json_decode($row->aliases ?? '[]', true) ?: [] as $alias) {
                $known[strtolower(trim((string) $alias))] = true;
            }
        }
        $now = now();
        foreach (self::ROWS as [$name, $aliases, $category, $units]) {
            if (isset($known[$name])) {
                continue;
            }
            DB::table('ingredient_catalog')->insert([
                'canonical_name' => $name,
                'aliases' => json_encode($aliases),
                'category' => $category,
                'is_approved' => true,
                'default_units' => json_encode($units),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $known[$name] = true;
        }
    }

    public function down(): void
    {
        // Intentionally a no-op: these rows may have existed before (seeders, admins), and removing
        // them would make pantry items with those names unsavable. They are harmless to keep.
    }
};
