<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pantry staples ("always have": salt, oil, garlic, toyo, patis, suka…).
 * A staple counts as in stock for matching and planning, is never a shortage,
 * and is never deducted when a meal is cooked.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pantry_items', function (Blueprint $table) {
            $table->boolean('is_staple')->default(false)->after('freshness_status');
        });
    }

    public function down(): void
    {
        Schema::table('pantry_items', function (Blueprint $table) {
            $table->dropColumn('is_staple');
        });
    }
};
