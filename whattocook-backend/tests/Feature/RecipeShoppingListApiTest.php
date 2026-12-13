<?php

namespace Tests\Feature;

use App\Models\PantryItem;
use App\Models\Recipe;
use App\Models\ShoppingList;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RecipeShoppingListApiTest extends TestCase
{
    use RefreshDatabase;

    private function recipe(User $owner, array $ingredients, int $servings = 4): Recipe
    {
        $recipe = Recipe::create(['name' => 'Test Stew '.uniqid(), 'instructions' => 'Cook.', 'servings' => $servings, 'created_by' => $owner->id]);
        foreach ($ingredients as $ingredient) {
            $recipe->ingredients()->create($ingredient);
        }

        return $recipe;
    }

    private function stock(User $user, string $name, float $value, string $unit, ?int $familyId = null): void
    {
        PantryItem::create(['user_id' => $user->id, 'family_id' => $familyId, 'name' => $name, 'quantity' => (string) $value, 'quantity_value' => $value, 'unit' => $unit, 'freshness_status' => 'fresh']);
    }

    /** @return array{0: User, 1: User, 2: array} owner, accepted member, family */
    private function household(): array
    {
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $family = $this->actingAs($owner, 'sanctum')->postJson('/api/families', ['name' => 'Shared Kitchen'])->json();
        $invitation = $this->actingAs($owner, 'sanctum')->postJson("/api/families/{$family['id']}/members", ['email' => $member->email, 'role' => 'member'])->json('invitation');
        $this->actingAs($member, 'sanctum')->postJson("/api/family-invitations/{$invitation['id']}/accept");

        return [$owner, $member, $family];
    }

    public function test_pantry_check_scales_to_the_servings_and_reports_each_status(): void
    {
        $user = User::factory()->create();
        $recipe = $this->recipe($user, [
            ['name' => 'Rice', 'quantity' => '1', 'unit' => 'kg'],
            ['name' => 'Chicken', 'quantity' => '500', 'unit' => 'g'],
            ['name' => 'Tomatoes', 'quantity' => '2', 'unit' => 'pcs'],
        ]);
        $this->stock($user, 'Rice', 5, 'kg');
        $this->stock($user, 'Chicken', 600, 'g');

        $rows = $this->actingAs($user, 'sanctum')->getJson("/api/recipes/{$recipe->id}/pantry-check?servings=8")
            ->assertOk()->assertJsonPath('scope', 'personal')->assertJsonPath('servings', 8)->json('ingredients');
        $by = collect($rows)->keyBy('name');

        $this->assertSame('ready', $by['Rice']['status']);          // 2 kg needed, 5 kg in stock
        $this->assertEquals(1000, $by['Chicken']['required_quantity']); // 500 g doubled for 8 servings
        $this->assertSame('low_stock', $by['Chicken']['status']);
        $this->assertEquals(400, $by['Chicken']['missing_quantity']);
        $this->assertSame('missing', $by['Tomatoes']['status']);
        $this->assertEquals(4, $by['Tomatoes']['required_quantity']);
    }

    public function test_alternatives_are_never_offered_or_shopped_for(): void
    {
        $user = User::factory()->create();
        $recipe = $this->recipe($user, [
            ['name' => 'Chicken', 'quantity' => '500', 'unit' => 'g'],
            ['name' => 'Tofu', 'quantity' => '300', 'unit' => 'g', 'is_substitute' => true],
        ]);

        $names = collect($this->actingAs($user, 'sanctum')->getJson("/api/recipes/{$recipe->id}/pantry-check")->json('ingredients'))->pluck('name')->all();
        $this->assertSame(['Chicken'], $names);

        $this->actingAs($user, 'sanctum')->postJson("/api/recipes/{$recipe->id}/shopping-list")->assertCreated();
        $this->assertSame(['Chicken'], ShoppingList::pluck('ingredient_name')->all());
    }

    public function test_adding_chosen_ingredients_scales_them_and_uses_the_shortfall_for_low_stock(): void
    {
        $user = User::factory()->create();
        $recipe = $this->recipe($user, [
            ['name' => 'Rice', 'quantity' => '1', 'unit' => 'kg'],
            ['name' => 'Chicken', 'quantity' => '500', 'unit' => 'g'],
            ['name' => 'Tomatoes', 'quantity' => '2', 'unit' => 'pcs'],
        ]);
        $this->stock($user, 'Rice', 5, 'kg');
        $this->stock($user, 'Chicken', 600, 'g');

        $response = $this->actingAs($user, 'sanctum')->postJson("/api/recipes/{$recipe->id}/shopping-list", [
            'servings' => 8, 'names' => ['Chicken', 'Tomatoes', 'Rice'], // rice is in stock but the user chose it anyway
        ])->assertCreated();

        $response->assertJsonPath('message', 'Added 3 items to your personal shopping list.');
        $items = ShoppingList::all()->keyBy('ingredient_name');
        $this->assertEquals(400, $items['Chicken']->quantity);   // shortfall only
        $this->assertEquals(4, $items['Tomatoes']->quantity);    // not in the pantry: full scaled amount
        $this->assertEquals(2, $items['Rice']->quantity);        // chosen although in stock: full scaled amount
    }

    public function test_only_the_chosen_ingredients_are_added(): void
    {
        $user = User::factory()->create();
        $recipe = $this->recipe($user, [['name' => 'Rice', 'quantity' => '1', 'unit' => 'kg'], ['name' => 'Chicken', 'quantity' => '500', 'unit' => 'g']]);

        $this->actingAs($user, 'sanctum')->postJson("/api/recipes/{$recipe->id}/shopping-list", ['names' => ['Chicken']])->assertCreated();

        $this->assertSame(['Chicken'], ShoppingList::pluck('ingredient_name')->all());
    }

    public function test_without_a_choice_it_still_adds_only_what_the_pantry_cannot_cover(): void
    {
        $user = User::factory()->create();
        $recipe = $this->recipe($user, [['name' => 'Rice', 'quantity' => '1', 'unit' => 'kg'], ['name' => 'Tomatoes', 'quantity' => '2', 'unit' => 'pcs']]);
        $this->stock($user, 'Rice', 5, 'kg');

        $this->actingAs($user, 'sanctum')->postJson("/api/recipes/{$recipe->id}/shopping-list")
            ->assertCreated()->assertJsonPath('message', 'Added 1 missing item to your personal shopping list.')->assertJsonPath('added', 1);

        $this->assertSame(['Tomatoes'], ShoppingList::pluck('ingredient_name')->all());
    }

    public function test_the_check_tells_the_app_what_is_already_on_the_list_so_it_is_not_added_twice(): void
    {
        $user = User::factory()->create();
        $recipe = $this->recipe($user, [['name' => 'Tomatoes', 'quantity' => '2', 'unit' => 'pcs']]);
        $this->actingAs($user, 'sanctum')->postJson("/api/recipes/{$recipe->id}/shopping-list", ['names' => ['Tomatoes']])->assertCreated();

        $this->actingAs($user, 'sanctum')->getJson("/api/recipes/{$recipe->id}/pantry-check")
            ->assertOk()->assertJsonPath('ingredients.0.on_list', true);
    }

    public function test_household_members_share_one_list_everyone_can_see_and_edit_but_personal_lists_stay_private(): void
    {
        [$owner, $member, $family] = $this->household();
        $outsider = User::factory()->create();
        $recipe = $this->recipe($owner, [['name' => 'Tomatoes', 'quantity' => '2', 'unit' => 'pcs']]);

        // A member can add to the household list...
        $this->actingAs($member, 'sanctum')->postJson("/api/recipes/{$recipe->id}/shopping-list", ['family_id' => $family['id'], 'names' => ['Tomatoes']])
            ->assertCreated()->assertJsonPath('message', 'Added 1 item to your household shopping list.');
        $itemId = ShoppingList::where('family_id', $family['id'])->value('id');

        // ...the owner sees it and can edit it...
        $this->actingAs($owner, 'sanctum')->getJson('/api/shopping-list')->assertOk()->assertJsonPath('0.ingredient_name', 'Tomatoes');
        $this->actingAs($owner, 'sanctum')->putJson("/api/shopping-list/{$itemId}", ['quantity' => '6'])->assertOk();
        $this->assertEquals(6, ShoppingList::find($itemId)->quantity);

        // ...and a non-member can neither see, check, nor change it.
        $this->actingAs($outsider, 'sanctum')->getJson('/api/shopping-list')->assertOk()->assertJsonCount(0);
        $this->actingAs($outsider, 'sanctum')->getJson("/api/recipes/{$recipe->id}/pantry-check?family_id={$family['id']}")->assertForbidden();
        $this->actingAs($outsider, 'sanctum')->postJson("/api/recipes/{$recipe->id}/shopping-list", ['family_id' => $family['id'], 'names' => ['Tomatoes']])->assertForbidden();
        $this->actingAs($outsider, 'sanctum')->putJson("/api/shopping-list/{$itemId}", ['quantity' => '99'])->assertForbidden();

        // A personal list item of the owner is not visible to the member.
        $this->actingAs($owner, 'sanctum')->postJson("/api/recipes/{$recipe->id}/shopping-list", ['names' => ['Tomatoes']])->assertCreated();
        $this->actingAs($member, 'sanctum')->getJson('/api/shopping-list')->assertOk()->assertJsonCount(1);
    }

    public function test_the_household_check_uses_the_shared_pantry_not_the_personal_one(): void
    {
        [$owner, , $family] = $this->household();
        $recipe = $this->recipe($owner, [['name' => 'Rice', 'quantity' => '1', 'unit' => 'kg']]);
        $this->stock($owner, 'Rice', 5, 'kg', null);            // personal stock only

        $this->actingAs($owner, 'sanctum')->getJson("/api/recipes/{$recipe->id}/pantry-check")->assertJsonPath('ingredients.0.status', 'ready');
        $this->actingAs($owner, 'sanctum')->getJson("/api/recipes/{$recipe->id}/pantry-check?family_id={$family['id']}")->assertJsonPath('ingredients.0.status', 'missing');
    }

    public function test_servings_must_be_a_sensible_number(): void
    {
        $user = User::factory()->create();
        $recipe = $this->recipe($user, [['name' => 'Rice', 'quantity' => '1', 'unit' => 'kg']]);

        $this->actingAs($user, 'sanctum')->getJson("/api/recipes/{$recipe->id}/pantry-check?servings=0")->assertUnprocessable();
        $this->actingAs($user, 'sanctum')->postJson("/api/recipes/{$recipe->id}/shopping-list", ['servings' => 5000])->assertUnprocessable();
    }

    public function test_two_household_members_adding_the_same_ingredient_share_one_row(): void
    {
        [$owner, $member, $family] = $this->household();
        $recipe = $this->recipe($owner, [['name' => 'Tomatoes', 'quantity' => '2', 'unit' => 'pcs']]);

        $this->actingAs($owner, 'sanctum')->postJson("/api/recipes/{$recipe->id}/shopping-list", ['family_id' => $family['id'], 'names' => ['Tomatoes']])->assertCreated();
        $this->actingAs($member, 'sanctum')->postJson("/api/recipes/{$recipe->id}/shopping-list", ['family_id' => $family['id'], 'names' => ['Tomatoes']])->assertCreated();

        $rows = ShoppingList::where('family_id', $family['id'])->get();
        $this->assertCount(1, $rows);              // one shared row, not one per member
        $this->assertEquals(4, $rows[0]->quantity);
    }

    public function test_already_on_the_list_means_the_same_name_and_unit_the_list_would_merge_on(): void
    {
        $user = User::factory()->create();
        $recipe = $this->recipe($user, [['name' => 'Chicken', 'quantity' => '500', 'unit' => 'g'], ['name' => 'Rice', 'quantity' => '1', 'unit' => 'kg']]);
        ShoppingList::create(['user_id' => $user->id, 'ingredient_name' => 'chicken', 'quantity' => '1', 'unit' => 'kg', 'is_purchased' => false]); // other unit
        ShoppingList::create(['user_id' => $user->id, 'ingredient_name' => 'RICE', 'quantity' => '3', 'unit' => 'kg', 'is_purchased' => false]);  // same name (any case) and unit

        $by = collect($this->actingAs($user, 'sanctum')->getJson("/api/recipes/{$recipe->id}/pantry-check")->json('ingredients'))->keyBy('name');

        $this->assertFalse($by['Chicken']['on_list']);   // a 1 kg row would not merge with 500 g, so it is not "already on the list"
        $this->assertTrue($by['Rice']['on_list']);
        $this->assertSame('3', $by['Rice']['list_quantity']);
    }

    public function test_adding_the_same_ingredient_twice_adds_the_amounts_together(): void
    {
        $user = User::factory()->create();
        $recipe = $this->recipe($user, [['name' => 'Tomatoes', 'quantity' => '2', 'unit' => 'pcs']]);

        $this->actingAs($user, 'sanctum')->postJson("/api/recipes/{$recipe->id}/shopping-list", ['names' => ['Tomatoes']])->assertCreated();
        $this->actingAs($user, 'sanctum')->postJson("/api/recipes/{$recipe->id}/shopping-list", ['names' => ['Tomatoes']])->assertCreated();

        $this->assertCount(1, ShoppingList::all());
        $this->assertEquals(4, ShoppingList::first()->quantity);   // why the app marks it "Already on your list" and unticks it
    }

    public function test_names_match_without_regard_to_case_and_unknown_names_add_nothing(): void
    {
        $user = User::factory()->create();
        $recipe = $this->recipe($user, [['name' => 'Tomatoes', 'quantity' => '2', 'unit' => 'pcs']]);

        $this->actingAs($user, 'sanctum')->postJson("/api/recipes/{$recipe->id}/shopping-list", ['names' => ['tOmAtOeS', 'tomatoes']])
            ->assertCreated()->assertJsonPath('message', 'Added 1 item to your personal shopping list.'); // one row, even if named twice
        $this->actingAs($user, 'sanctum')->postJson("/api/recipes/{$recipe->id}/shopping-list", ['names' => ['unicorn']])
            ->assertCreated()->assertJsonPath('message', 'Nothing was added.');
        $this->assertCount(1, ShoppingList::all());
    }

    public function test_a_staple_chosen_on_purpose_and_an_amount_that_cannot_be_measured_both_get_sensible_rows(): void
    {
        $user = User::factory()->create();
        $recipe = $this->recipe($user, [
            ['name' => 'Salt', 'quantity' => 'to taste', 'unit' => null],
            ['name' => 'Garlic', 'quantity' => '3', 'unit' => 'cloves'],
        ]);
        PantryItem::create(['user_id' => $user->id, 'name' => 'Garlic', 'quantity' => '1', 'quantity_value' => 1, 'unit' => 'head', 'freshness_status' => 'fresh', 'is_staple' => true]);

        $rows = collect($this->actingAs($user, 'sanctum')->getJson("/api/recipes/{$recipe->id}/pantry-check")->json('ingredients'))->keyBy('name');
        $this->assertTrue($rows['Garlic']['is_staple']);
        $this->assertSame('ready', $rows['Garlic']['status']);
        $this->assertSame('needs_review', $rows['Salt']['status']);   // "to taste": nothing to compute

        $this->actingAs($user, 'sanctum')->postJson("/api/recipes/{$recipe->id}/shopping-list", ['names' => ['Salt', 'Garlic']])->assertCreated();
        $items = ShoppingList::all()->keyBy('ingredient_name');
        $this->assertSame('to taste', $items['Salt']->quantity);       // original wording kept, never guessed
        $this->assertEquals(3, $items['Garlic']->quantity);
    }

    public function test_the_low_stock_shortfall_comes_from_the_household_pantry(): void
    {
        [$owner, $member, $family] = $this->household();
        $recipe = $this->recipe($owner, [['name' => 'Chicken', 'quantity' => '500', 'unit' => 'g']]);
        $this->stock($owner, 'Chicken', 200, 'g', $family['id']);

        $this->actingAs($member, 'sanctum')->postJson("/api/recipes/{$recipe->id}/shopping-list", ['family_id' => $family['id'], 'names' => ['Chicken']])->assertCreated();

        $this->assertEquals(300, ShoppingList::where('family_id', $family['id'])->first()->quantity);
    }

    public function test_adding_with_servings_but_no_choice_scales_what_is_missing(): void
    {
        $user = User::factory()->create();
        $recipe = $this->recipe($user, [['name' => 'Tomatoes', 'quantity' => '2', 'unit' => 'pcs']], 4);

        $this->actingAs($user, 'sanctum')->postJson("/api/recipes/{$recipe->id}/shopping-list", ['servings' => 12])->assertCreated();

        $this->assertEquals(6, ShoppingList::first()->quantity);        // 2 pcs for 4 servings -> 6 pcs for 12
    }

    public function test_the_quick_add_button_is_safe_to_press_twice_or_from_two_screens(): void
    {
        $user = User::factory()->create();
        $recipe = $this->recipe($user, [['name' => 'Tomatoes', 'quantity' => '2', 'unit' => 'pcs'], ['name' => 'Rice', 'quantity' => '1', 'unit' => 'kg']]);

        $this->actingAs($user, 'sanctum')->postJson("/api/recipes/{$recipe->id}/shopping-list")
            ->assertCreated()->assertJsonPath('added', 2)->assertJsonPath('already_on_list', 0);
        $second = $this->actingAs($user, 'sanctum')->postJson("/api/recipes/{$recipe->id}/shopping-list")->assertCreated();

        $second->assertJsonPath('added', 0)->assertJsonPath('already_on_list', 2)
            ->assertJsonPath('message', 'Everything missing is already on your personal shopping list.');
        $this->assertCount(2, ShoppingList::all());
        $this->assertEquals(2, ShoppingList::where('ingredient_name', 'Tomatoes')->value('quantity')); // not 4
    }

    public function test_the_quick_add_tells_you_when_nothing_is_missing(): void
    {
        $user = User::factory()->create();
        $recipe = $this->recipe($user, [['name' => 'Rice', 'quantity' => '1', 'unit' => 'kg']]);
        $this->stock($user, 'Rice', 5, 'kg');

        $this->actingAs($user, 'sanctum')->postJson("/api/recipes/{$recipe->id}/shopping-list")
            ->assertCreated()->assertJsonPath('added', 0)->assertJsonPath('message', 'Nothing is missing. Your pantry covers this recipe.');
        $this->assertCount(0, ShoppingList::all());
    }

    public function test_alternatives_are_not_required_to_cook_and_are_not_deducted(): void
    {
        $user = User::factory()->create();
        $recipe = $this->recipe($user, [
            ['name' => 'Chicken', 'quantity' => '500', 'unit' => 'g'],
            ['name' => 'Tofu', 'quantity' => '300', 'unit' => 'g', 'is_substitute' => true],
        ], 4);
        $this->stock($user, 'Chicken', 1000, 'g');                       // the alternative is NOT in the pantry
        $planId = $this->actingAs($user, 'sanctum')->postJson('/api/meal-plans', [
            'recipe_id' => $recipe->id, 'planned_date' => now()->toDateString(), 'meal_type' => 'dinner', 'servings' => 4,
        ])->assertCreated()->json('id');

        $this->actingAs($user, 'sanctum')->getJson("/api/meal-plans/{$planId}/preflight")
            ->assertOk()->assertJsonPath('can_cook_from_pantry', true)->assertJsonCount(1, 'ingredients');

        $this->stock($user, 'Tofu', 500, 'g');                          // and now it is, but it is optional
        $this->actingAs($user, 'sanctum')->postJson("/api/meal-plans/{$planId}/complete")->assertOk();

        $this->assertEquals(500, PantryItem::where('name', 'Chicken')->value('quantity_value'));   // 1000 g - 500 g
        $this->assertEquals(500, PantryItem::where('name', 'Tofu')->value('quantity_value'));      // untouched
    }

    public function test_the_quick_add_adds_only_the_difference_when_the_list_already_has_some(): void
    {
        $user = User::factory()->create();
        $recipe = $this->recipe($user, [['name' => 'Rice', 'quantity' => '2', 'unit' => 'kg']]);
        ShoppingList::create(['user_id' => $user->id, 'ingredient_name' => 'Rice', 'quantity' => '0.5', 'unit' => 'kg', 'is_purchased' => false]);

        $this->actingAs($user, 'sanctum')->postJson("/api/recipes/{$recipe->id}/shopping-list")
            ->assertCreated()->assertJsonPath('added', 1)->assertJsonPath('already_on_list', 0);
        $this->assertEquals(2, ShoppingList::where('ingredient_name', 'Rice')->value('quantity'));      // 0.5 + the missing 1.5

        $this->actingAs($user, 'sanctum')->postJson("/api/recipes/{$recipe->id}/shopping-list")
            ->assertCreated()->assertJsonPath('added', 0)->assertJsonPath('already_on_list', 1);
        $this->assertEquals(2, ShoppingList::where('ingredient_name', 'Rice')->value('quantity'));      // pressing again changes nothing
    }

    public function test_the_quick_add_leaves_a_row_with_an_unmeasurable_amount_alone(): void
    {
        $user = User::factory()->create();
        $recipe = $this->recipe($user, [['name' => 'Rice', 'quantity' => '2', 'unit' => 'kg']]);
        ShoppingList::create(['user_id' => $user->id, 'ingredient_name' => 'Rice', 'quantity' => 'a big bag', 'unit' => 'kg', 'is_purchased' => false]);

        $this->actingAs($user, 'sanctum')->postJson("/api/recipes/{$recipe->id}/shopping-list")->assertCreated()->assertJsonPath('added', 0);

        $this->assertSame('a big bag', ShoppingList::value('quantity'));
    }

    public function test_editing_a_list_item_updates_the_name_amount_unit_and_the_buy_suggestion(): void
    {
        $user = User::factory()->create();
        $item = ShoppingList::create(['user_id' => $user->id, 'ingredient_name' => 'Rice', 'quantity' => '1', 'unit' => 'kg', 'purchase_quantity' => '1', 'purchase_unit' => 'kg', 'purchase_note' => 'old', 'is_purchased' => false]);

        $response = $this->actingAs($user, 'sanctum')->putJson("/api/shopping-list/{$item->id}", ['ingredient_name' => 'brown rice', 'quantity' => '3', 'unit' => 'kg'])->assertOk();

        $response->assertJsonPath('quantity', '3')->assertJsonPath('unit', 'kg');
        $this->assertSame('3000', $item->fresh()->purchase_quantity);       // the "Buy:" line follows the edit (the service shows 3 kg as 3000 g)
        $this->assertNotSame('old', $item->fresh()->purchase_note);
        $this->assertSame('brown rice', mb_strtolower($item->fresh()->ingredient_name));
    }

    public function test_editing_only_the_name_leaves_the_amounts_alone(): void
    {
        $user = User::factory()->create();
        $item = ShoppingList::create(['user_id' => $user->id, 'ingredient_name' => 'Rice', 'quantity' => '2', 'unit' => 'kg', 'purchase_quantity' => '2', 'purchase_unit' => 'kg', 'is_purchased' => false]);

        $this->actingAs($user, 'sanctum')->putJson("/api/shopping-list/{$item->id}", ['ingredient_name' => 'Jasmine rice'])->assertOk();

        $this->assertSame('2', $item->fresh()->quantity);
        $this->assertSame('2', $item->fresh()->purchase_quantity);
    }

    public function test_clearing_the_amount_asks_to_confirm_it_and_nobody_else_can_edit_a_personal_item(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $item = ShoppingList::create(['user_id' => $user->id, 'ingredient_name' => 'Rice', 'quantity' => '2', 'unit' => 'kg', 'purchase_quantity' => '2', 'purchase_unit' => 'kg', 'is_purchased' => false]);

        $this->actingAs($other, 'sanctum')->putJson("/api/shopping-list/{$item->id}", ['quantity' => '99'])->assertForbidden();
        $this->actingAs($user, 'sanctum')->putJson("/api/shopping-list/{$item->id}", ['quantity' => null])->assertOk();

        $this->assertNull($item->fresh()->quantity);
        $this->assertNull($item->fresh()->purchase_quantity);
        $this->assertSame('Amount to confirm', $item->fresh()->purchase_note);
    }

    public function test_the_quick_add_also_adds_a_missing_ingredient_that_has_no_amount(): void
    {
        $user = User::factory()->create();
        $recipe = $this->recipe($user, [['name' => 'Rice', 'quantity' => '1', 'unit' => 'kg'], ['name' => 'Black pepper', 'quantity' => null, 'unit' => null]]);
        $this->stock($user, 'Rice', 5, 'kg');

        $this->actingAs($user, 'sanctum')->postJson("/api/recipes/{$recipe->id}/shopping-list")->assertCreated()->assertJsonPath('added', 1);

        $this->assertSame(['Black pepper'], ShoppingList::pluck('ingredient_name')->all());
    }

    public function test_renaming_an_item_to_match_another_open_row_merges_them(): void
    {
        $user = User::factory()->create();
        $rice = ShoppingList::create(['user_id' => $user->id, 'ingredient_name' => 'Rice', 'quantity' => '1', 'unit' => 'kg', 'is_purchased' => false]);
        $other = ShoppingList::create(['user_id' => $user->id, 'ingredient_name' => 'Jasmine rice', 'quantity' => '2', 'unit' => 'kg', 'is_purchased' => false]);

        $this->actingAs($user, 'sanctum')->putJson("/api/shopping-list/{$other->id}", ['ingredient_name' => 'rice'])->assertOk();

        $rows = ShoppingList::where('user_id', $user->id)->get();
        $this->assertCount(1, $rows);
        $this->assertEquals(3, $rows->first()->quantity);   // 1 kg + 2 kg in one row
        $this->assertSame($rice->id, $rows->first()->id);
    }

    public function test_manual_list_items_reject_nonpositive_numeric_quantities_but_keep_descriptive_amounts(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')->postJson('/api/shopping-list', [
            'ingredient_name' => 'Rice', 'quantity' => '0', 'unit' => 'kg',
        ])->assertUnprocessable()->assertJsonValidationErrors('quantity');
        $this->actingAs($user, 'sanctum')->postJson('/api/shopping-list', [
            'ingredient_name' => 'Rice', 'quantity' => '-1', 'unit' => 'kg',
        ])->assertUnprocessable()->assertJsonValidationErrors('quantity');

        $this->actingAs($user, 'sanctum')->postJson('/api/shopping-list', [
            'ingredient_name' => 'Pepper', 'quantity' => 'to taste',
        ])->assertCreated()->assertJsonPath('quantity', 'to taste');
        $this->assertDatabaseHas('shopping_lists', ['user_id' => $user->id, 'ingredient_name' => 'black pepper', 'quantity' => 'to taste']);
    }
}
