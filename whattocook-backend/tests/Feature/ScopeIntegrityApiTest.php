<?php

namespace Tests\Feature;

use App\Models\FamilyMember;
use App\Models\MealPlan;
use App\Models\PantryItem;
use App\Models\Recipe;
use App\Models\ShoppingList;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Personal vs family scope must hold for every write, including after someone leaves a
 * household and when a request tries to move a row between scopes (review 2026-11-28).
 */
class ScopeIntegrityApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_removed_member_loses_access_to_family_pantry_items_they_created(): void
    {
        [$owner, $member, $family] = $this->family();
        $eggs = $this->actingAs($member, 'sanctum')->postJson('/api/pantry', [
            'name' => 'rice', 'quantity' => 2, 'unit' => 'kg', 'family_id' => $family['id'],
        ])->assertCreated()->json('item');

        $this->actingAs($owner, 'sanctum')->deleteJson("/api/families/{$family['id']}/members/{$member->id}")->assertSuccessful();

        $listed = collect($this->actingAs($member, 'sanctum')->getJson('/api/pantry')->assertOk()->json())->pluck('id');
        $this->assertNotContains($eggs['id'], $listed->all(), 'former member must not see household stock');
        $this->actingAs($member, 'sanctum')->putJson("/api/pantry/{$eggs['id']}", ['quantity' => 9])->assertNotFound();
        $this->actingAs($member, 'sanctum')->patchJson("/api/pantry/{$eggs['id']}/freshness", ['action' => 'spoiled'])->assertNotFound();
        $this->actingAs($member, 'sanctum')->deleteJson("/api/pantry/{$eggs['id']}")->assertNotFound();
        $this->assertDatabaseHas('pantry_items', ['id' => $eggs['id'], 'family_id' => $family['id'], 'quantity_value' => 2]);
    }

    public function test_pantry_items_cannot_be_moved_to_another_scope_by_an_update(): void
    {
        [$owner, , $family] = $this->family();
        $other = $this->actingAs($owner, 'sanctum')->postJson('/api/families', ['name' => 'Other household'])->json();
        $item = $this->actingAs($owner, 'sanctum')->postJson('/api/pantry', [
            'name' => 'rice', 'quantity' => 1, 'unit' => 'kg', 'family_id' => $family['id'],
        ])->assertCreated()->json('item');

        $this->actingAs($owner, 'sanctum')->putJson("/api/pantry/{$item['id']}", ['family_id' => $other['id']])
            ->assertUnprocessable()->assertJsonValidationErrors('family_id');
        $this->actingAs($owner, 'sanctum')->putJson("/api/pantry/{$item['id']}", ['family_id' => null])
            ->assertUnprocessable()->assertJsonValidationErrors('family_id');
        $this->assertDatabaseHas('pantry_items', ['id' => $item['id'], 'family_id' => $family['id']]);
    }

    public function test_an_undated_staple_with_a_purchase_date_can_still_be_edited(): void
    {
        $user = User::factory()->create();
        $rice = $this->actingAs($user, 'sanctum')->postJson('/api/pantry', [
            'name' => 'rice', 'quantity' => 1, 'unit' => 'kg', 'purchase_date' => '2026-11-01',
        ])->assertCreated()->json('item');

        $this->actingAs($user, 'sanctum')->putJson("/api/pantry/{$rice['id']}", ['quantity' => 2])
            ->assertOk()->assertJsonPath('item.quantity_value', '2.000');
    }

    public function test_dates_are_compared_as_dates_not_strings(): void
    {
        $user = User::factory()->create();
        // "2026-9-1" sorts after "2026-10-01" as a string but is the earlier date.
        $this->actingAs($user, 'sanctum')->postJson('/api/pantry', [
            'name' => 'chicken', 'quantity' => 1, 'unit' => 'kg', 'purchase_date' => '2026-9-1', 'expiry_date' => '2026-10-01',
        ])->assertCreated();
        $this->actingAs($user, 'sanctum')->postJson('/api/pantry', [
            'name' => 'chicken', 'quantity' => 1, 'unit' => 'kg', 'purchase_date' => '2026-10-02', 'expiry_date' => '2026-10-01',
        ])->assertUnprocessable()->assertJsonValidationErrors('expiry_date');
    }

    public function test_a_family_meal_plan_cannot_be_moved_out_of_its_household_by_an_update(): void
    {
        [$owner, $member, $family] = $this->family();
        $recipe = Recipe::create(['name' => 'Tinola', 'instructions' => 'Cook.', 'servings' => 2]);
        $plan = $this->actingAs($owner, 'sanctum')->postJson('/api/meal-plans', [
            'recipe_id' => $recipe->id, 'family_id' => $family['id'], 'planned_date' => '2026-08-03', 'meal_type' => 'dinner', 'servings' => 2,
        ])->assertCreated()->json();

        $this->actingAs($member, 'sanctum')->putJson("/api/meal-plans/{$plan['id']}", ['family_id' => null])
            ->assertUnprocessable()->assertJsonValidationErrors('family_id');
        $this->assertDatabaseHas('meal_plans', ['id' => $plan['id'], 'family_id' => $family['id']]);
    }

    public function test_a_family_shopping_item_cannot_be_moved_out_of_its_household_by_an_update(): void
    {
        [$owner, $member, $family] = $this->family();
        $item = ShoppingList::create(['user_id' => $owner->id, 'family_id' => $family['id'], 'ingredient_name' => 'rice', 'quantity' => '1', 'unit' => 'kg']);

        $this->actingAs($member, 'sanctum')->putJson("/api/shopping-list/{$item->id}", ['family_id' => null])
            ->assertUnprocessable()->assertJsonValidationErrors('family_id');
        $this->assertDatabaseHas('shopping_lists', ['id' => $item->id, 'family_id' => $family['id']]);
    }

    public function test_delete_bought_items_only_clears_the_list_in_view(): void
    {
        [$owner, , $family] = $this->family();
        $personal = ShoppingList::create(['user_id' => $owner->id, 'ingredient_name' => 'salt', 'is_purchased' => true]);
        $shared = ShoppingList::create(['user_id' => $owner->id, 'family_id' => $family['id'], 'ingredient_name' => 'rice', 'is_purchased' => true]);

        $this->actingAs($owner, 'sanctum')->deleteJson('/api/shopping-list/purchased')->assertOk()->assertJsonPath('deleted', 1);
        $this->assertDatabaseMissing('shopping_lists', ['id' => $personal->id]);
        $this->assertDatabaseHas('shopping_lists', ['id' => $shared->id]);

        $this->actingAs($owner, 'sanctum')->deleteJson("/api/shopping-list/purchased?family_id={$family['id']}")->assertOk()->assertJsonPath('deleted', 1);
        $this->assertDatabaseMissing('shopping_lists', ['id' => $shared->id]);
    }

    public function test_an_array_family_id_is_a_validation_error_not_a_server_error(): void
    {
        $user = User::factory()->create();
        foreach (['/api/pantry' => ['name' => 'rice', 'quantity' => 1, 'unit' => 'kg'], '/api/shopping-list' => ['ingredient_name' => 'rice']] as $url => $body) {
            $this->actingAs($user, 'sanctum')->postJson($url, $body + ['family_id' => [1]])->assertUnprocessable();
        }
    }

    public function test_a_member_cannot_edit_another_members_draft_meal_outside_the_batch(): void
    {
        [$owner, $member, $family] = $this->family();
        $third = User::factory()->create();
        FamilyMember::create(['family_id' => $family['id'], 'user_id' => $third->id, 'role' => 'member', 'status' => 'accepted']);
        $recipe = Recipe::create(['name' => 'Tinola', 'instructions' => 'Cook.', 'servings' => 2]);
        $draft = MealPlan::create(['user_id' => $member->id, 'family_id' => $family['id'], 'recipe_id' => $recipe->id, 'planned_date' => '2026-08-03', 'meal_type' => 'dinner', 'servings' => 2, 'status' => 'draft']);

        $this->actingAs($third, 'sanctum')->putJson("/api/meal-plans/{$draft->id}", ['servings' => 9])->assertForbidden();
        $this->actingAs($third, 'sanctum')->deleteJson("/api/meal-plans/{$draft->id}")->assertForbidden();
        $this->assertDatabaseHas('meal_plans', ['id' => $draft->id, 'servings' => 2]);
    }

    private function family(): array
    {
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $family = $this->actingAs($owner, 'sanctum')->postJson('/api/families', ['name' => 'Santos'])->json();
        FamilyMember::create(['family_id' => $family['id'], 'user_id' => $member->id, 'role' => 'member', 'status' => 'accepted']);

        return [$owner, $member, $family];
    }
}
