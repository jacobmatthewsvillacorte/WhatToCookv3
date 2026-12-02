<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A meal slot (date + breakfast/lunch/dinner) can hold several dishes: one meal_plans row per dish.
 *  - dish_order: 1 is the main dish; existing rows are all 1, so nothing changes for them.
 *  - portion_share: the share of the people's portions this dish is cooked for (null = 1, the old behaviour).
 *  - portion_custom: true when the cook set the amount by hand, so changing the people or the other dishes
 *    does not rescale it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('meal_plans', function (Blueprint $table) {
            $table->unsignedTinyInteger('dish_order')->default(1);
            $table->decimal('portion_share', 4, 2)->nullable();
            $table->boolean('portion_custom')->default(false);
            $table->index(['user_id', 'family_id', 'planned_date', 'meal_type'], 'meal_plans_slot_index');
        });
    }

    public function down(): void
    {
        Schema::table('meal_plans', function (Blueprint $table) {
            $table->dropIndex('meal_plans_slot_index');
            $table->dropColumn(['dish_order', 'portion_share', 'portion_custom']);
        });
    }
};
