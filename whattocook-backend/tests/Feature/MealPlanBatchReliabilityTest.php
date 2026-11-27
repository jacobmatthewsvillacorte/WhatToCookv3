<?php

namespace Tests\Feature;

use App\Models\FamilyMember;
use App\Models\HouseholdProfile;
use App\Models\Recipe;
use App\Models\ShoppingList;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Batch save / generate reliability (review 2026-11-28). */
class MealPlanBatchReliabilityTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_saving_a_batch_twice_does_not_add_its_shortages_twice(): void
    {
        $user = User::factory()->create();
        $this->recipe($user, 'Chicken Tinola', 'chicken', '1', 'kg');
        $batchId = $this->actingAs($user, 'sanctum')->postJson('/api/meal-plan-batches/generate', [
            'start_date' => '2026-12-07', 'end_date' => '2026-12-07', 'meal_types' => ['dinner'], 'servings' => 2,
        ])->assertCreated()->json('batch.id');

        $this->actingAs($user, 'sanctum')->postJson("/api/meal-plan-batches/{$batchId}/save", ['add_shortages_to_shopping_list' => true])->assertOk();
        $this->actingAs($user, 'sanctum')->postJson("/api/meal-plan-batches/{$batchId}/save", ['add_shortages_to_shopping_list' => true])
            ->assertStatus(422);

        $this->assertSame(1, ShoppingList::where('user_id', $user->id)->count());
        $this->assertSame(1000.0, (float) ShoppingList::where('user_id', $user->id)->value('quantity'), '1 kg stored once, as 1000 g');
    }

    public function test_save_checks_child_safety_on_the_meal_date_not_today(): void
    {
        // Ari is 5 today (young-child rules apply) but turns 6 before the planned dinner.
        Carbon::setTestNow('2026-11-28 10:00:00');
        $owner = User::factory()->create();
        $family = $this->actingAs($owner, 'sanctum')->postJson('/api/families', ['name' => 'Santos'])->json();
        $ari = HouseholdProfile::create(['family_id' => $family['id'], 'name' => 'Ari', 'relation' => 'child', 'birth_date' => '2020-12-01']);
        $this->recipe($owner, 'Spicy Adobo', 'siling labuyo', '2', 'pcs');

        $batchId = $this->actingAs($owner, 'sanctum')->postJson('/api/meal-plan-batches/generate', [
            'family_id' => $family['id'], 'start_date' => '2026-12-10', 'end_date' => '2026-12-10',
            'meal_types' => ['dinner'], 'diner_profile_ids' => [$ari->id],
        ])->assertCreated()->json('batch.id');

        $this->actingAs($owner, 'sanctum')->postJson("/api/meal-plan-batches/{$batchId}/save")->assertOk();
    }

    public function test_a_malformed_attendance_date_is_a_validation_error(): void
    {
        $owner = User::factory()->create();
        $family = $this->actingAs($owner, 'sanctum')->postJson('/api/families', ['name' => 'Santos'])->json();
        $mika = HouseholdProfile::create(['family_id' => $family['id'], 'name' => 'Mika']);
        $this->recipe($owner, 'Chicken Tinola', 'chicken', '1', 'kg');

        foreach (['foo', '2026-12-7'] as $badKey) {
            $this->actingAs($owner, 'sanctum')->postJson('/api/meal-plan-batches/generate', [
                'family_id' => $family['id'], 'start_date' => '2026-12-07', 'end_date' => '2026-12-07', 'meal_types' => ['dinner'],
                'diner_profile_ids' => [$mika->id], 'attendance_by_date' => [$badKey => [$mika->id]],
            ])->assertUnprocessable()->assertJsonValidationErrors('attendance_by_date');
        }
    }

    private function recipe(User $user, string $name, string $ingredient, string $quantity, string $unit): Recipe
    {
        $recipe = Recipe::create(['name' => $name, 'instructions' => 'Cook.', 'servings' => 2, 'created_by' => $user->id]);
        $recipe->ingredients()->create(['name' => $ingredient, 'quantity' => $quantity, 'unit' => $unit]);

        return $recipe;
    }
}
