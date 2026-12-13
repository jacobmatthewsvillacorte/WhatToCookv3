<?php

namespace Tests\Unit;

use App\Models\MealPlan;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MealPlanSecondaryDishTest extends TestCase
{
    #[DataProvider('invalidSecondaryDishValues')]
    public function test_invalid_secondary_dish_json_returns_null(mixed $value): void
    {
        $plan = new MealPlan();
        $plan->setRawAttributes(['secondary_dish' => $value, 'family_id' => null], true);

        $this->assertNull($plan->secondary_dish);
    }

    public static function invalidSecondaryDishValues(): array
    {
        return [
            'malformed JSON' => ['not-json'],
            'JSON false' => ['false'],
            'JSON null' => ['null'],
            'JSON string' => ['"side dish"'],
            'JSON boolean' => ['true'],
            'native false' => [false],
            'native null' => [null],
        ];
    }
}
