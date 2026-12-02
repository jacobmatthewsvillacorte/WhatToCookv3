<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Receipts and shopping talk use Filipino names ("toyo", "liempo", "patis"). Adding them as aliases lets the receipt
 * scan suggest the catalog ingredient instead of calling the item "not a food". Only existing rows are touched.
 */
return new class extends Migration
{
    private const ALIASES = [
        'soy sauce' => ['toyo'],
        'fish sauce' => ['patis'],
        'pork belly' => ['liempo'],
        'pork' => ['baboy'],
        'chicken' => ['manok'],
        'beef' => ['baka'],
        'garlic' => ['bawang'],
        'eggplant' => ['talong'],
        'carrots' => ['karot'],
        'potatoes' => ['patatas'],
        'tomatoes' => ['kamatis'],
        'shrimp' => ['hipon'],
        'salt' => ['asin'],
        'milk' => ['gatas'],
        'eggs' => ['itlog'],
        'ginger' => ['luya'],
        'coconut milk' => ['gata'],
        'squash' => ['kalabasa'],
        'string beans' => ['sitaw'],
        'radish' => ['labanos'],
        'rice' => ['bigas'],
    ];

    public function up(): void
    {
        foreach (self::ALIASES as $canonicalName => $added) {
            $row = DB::table('ingredient_catalog')->where('canonical_name', $canonicalName)->first();
            if ($row) {
                $aliases = array_values(array_unique([...$this->aliasesOf($row), ...$added]));
                DB::table('ingredient_catalog')->where('id', $row->id)->update(['aliases' => json_encode($aliases)]);
            }
        }
    }

    public function down(): void
    {
        foreach (self::ALIASES as $canonicalName => $added) {
            $row = DB::table('ingredient_catalog')->where('canonical_name', $canonicalName)->first();
            if ($row) {
                $aliases = array_values(array_diff($this->aliasesOf($row), $added));
                DB::table('ingredient_catalog')->where('id', $row->id)->update(['aliases' => json_encode($aliases)]);
            }
        }
    }

    private function aliasesOf(object $row): array
    {
        return json_decode($row->aliases ?? '[]', true) ?: [];
    }
};
