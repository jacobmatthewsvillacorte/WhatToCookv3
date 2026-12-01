<?php

namespace Tests\Feature;

use App\Models\FamilyMember;
use App\Models\HouseholdProfile;
use App\Models\Profile;
use App\Models\Recipe;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TastePreferencesTest extends TestCase
{
    use RefreshDatabase;

    private function recipe(string $name, array $ingredients): Recipe
    {
        $recipe = Recipe::create(['name' => $name, 'instructions' => 'Cook.', 'servings' => 4, 'prep_time' => 10, 'cook_time' => 20, 'calories' => 300, 'protein' => 15, 'carbs' => 30, 'fat' => 8]);
        $recipe->ingredients()->createMany(array_map(fn ($n) => ['name' => $n, 'quantity' => '1', 'unit' => 'pc'], $ingredients));

        return $recipe;
    }

    public function test_liked_foods_rank_first_and_disliked_last_with_the_reason_on_the_card(): void
    {
        $user = User::factory()->create();
        Profile::forceCreate(['user_id' => $user->id, 'likes' => ['Mushroom'], 'dislikes' => ['eggplant']]);
        $this->recipe('Adobong Talong', ['eggplant', 'soy sauce']);
        $this->recipe('Plain Rice Bowl', ['rice']);
        $this->recipe('Mushroom Soup', ['mushrooms', 'water']);

        $rows = $this->actingAs($user, 'sanctum')->getJson('/api/recipes/recommendations')->assertOk()->json('recommendations');

        $this->assertSame(['Mushroom Soup', 'Plain Rice Bowl', 'Adobong Talong'], array_column(array_column($rows, 'recipe'), 'name'));
        $this->assertSame(['mushroom'], $rows[0]['preference']['liked']);
        $this->assertSame(['eggplant'], $rows[2]['preference']['disliked']);
        $this->assertSame([], $rows[1]['preference']['liked']);
    }

    public function test_dislikes_never_hide_a_recipe_and_match_whole_words_only(): void
    {
        $user = User::factory()->create();
        Profile::forceCreate(['user_id' => $user->id, 'dislikes' => ['egg']]);
        $this->recipe('Eggplant Stew', ['eggplant']);
        $this->recipe('Egg Rice', ['egg']);

        $rows = $this->actingAs($user, 'sanctum')->getJson('/api/recipes?include_match=1')->assertOk()->json('data');

        $this->assertCount(2, $rows);                                              // still listed
        $byName = collect($rows)->keyBy(fn ($r) => $r['recipe']['name']);
        $this->assertSame([], $byName['Eggplant Stew']['preference']['disliked']);  // "egg" is not "eggplant"
        $this->assertSame(['egg'], $byName['Egg Rice']['preference']['disliked']);
    }

    public function test_the_for_you_sort_puts_liked_recipes_first_and_name_sort_is_unchanged(): void
    {
        $user = User::factory()->create();
        Profile::forceCreate(['user_id' => $user->id, 'likes' => ['shrimp']]);
        $this->recipe('Adobo', ['pork']);
        $this->recipe('Sinigang', ['shrimp']);

        $forYou = $this->actingAs($user, 'sanctum')->getJson('/api/recipes?sort=for_you')->json('data.*.name');
        $byName = $this->actingAs($user, 'sanctum')->getJson('/api/recipes?sort=name')->json('data.*.name');

        $this->assertSame(['Sinigang', 'Adobo'], $forYou);
        $this->assertSame(['Adobo', 'Sinigang'], $byName);
    }

    public function test_a_household_card_counts_matches_but_never_names_the_foods(): void
    {
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $family = $this->actingAs($owner, 'sanctum')->postJson('/api/families', ['name' => 'Santos'])->json();
        FamilyMember::create(['family_id' => $family['id'], 'user_id' => $member->id, 'role' => 'member', 'status' => 'accepted']);
        HouseholdProfile::create(['family_id' => $family['id'], 'name' => 'Mika', 'dislikes' => ['squid'], 'likes' => ['shrimp'], 'visible_to_family' => ['likes' => true, 'dislikes' => true]]);
        HouseholdProfile::create(['family_id' => $family['id'], 'name' => 'Private Pat', 'dislikes' => ['mango']]);   // keeps it private
        $this->recipe('Mango Salad', ['mango']);
        $this->recipe('Calamares', ['squid']);
        $this->recipe('Shrimp Sinigang', ['shrimp']);

        $response = $this->actingAs($member, 'sanctum')->getJson('/api/recipes/recommendations?family_id='.$family['id'])->assertOk();
        $rows = collect($response->json('recommendations'))->keyBy(fn ($r) => $r['recipe']['name']);

        $this->assertSame(1, $rows['Calamares']['preference']['disliked_count']);
        $this->assertSame(1, $rows['Shrimp Sinigang']['preference']['liked_count']);
        $this->assertStringNotContainsString('squid', json_encode($rows['Calamares']['preference']));
        $this->assertStringNotContainsString('shrimp', json_encode($rows['Shrimp Sinigang']['preference']));
        $this->assertSame('Shrimp Sinigang', $response->json('recommendations.0.recipe.name'));
        // A member who did not share their dislikes is never revealed to another member...
        $this->assertSame(0, $rows['Mango Salad']['preference']['disliked_count']);
        $this->assertSame($rows['Mango Salad']['match_percentage'], $rows['Mango Salad']['rank_score']);
        // ...but the household owner sees everything.
        $ownerRows = collect($this->actingAs($owner, 'sanctum')->getJson('/api/recipes/recommendations?family_id='.$family['id'])->json('recommendations'))->keyBy(fn ($r) => $r['recipe']['name']);
        $this->assertSame(1, $ownerRows['Mango Salad']['preference']['disliked_count']);
    }

    public function test_plural_and_capital_spellings_match_either_way_round(): void
    {
        $user = User::factory()->create();
        Profile::forceCreate(['user_id' => $user->id, 'likes' => ['Mushrooms', 'tomato'], 'dislikes' => []]);
        $this->recipe('Mushroom Soup', ['mushroom']);
        $this->recipe('Tomato Salad', ['tomatoes']);

        $rows = collect($this->actingAs($user, 'sanctum')->getJson('/api/recipes?include_match=1')->json('data'))->keyBy(fn ($r) => $r['recipe']['name']);

        $this->assertSame(1, $rows['Mushroom Soup']['preference']['liked_count']);
        $this->assertSame(1, $rows['Tomato Salad']['preference']['liked_count']);
    }

    public function test_plurals_ending_in_e_and_alternatives_are_handled(): void
    {
        $user = User::factory()->create();
        Profile::forceCreate(['user_id' => $user->id, 'likes' => ['apple', 'noodle', 'Mushrooms'], 'dislikes' => ['tofu', 'mushroom']]);
        $this->recipe('Apple Pie', ['apples']);
        $this->recipe('Pancit', ['noodles']);
        $pork = $this->recipe('Pork Stew', ['pork']);
        $pork->ingredients()->create(['name' => 'tofu', 'quantity' => '1', 'unit' => 'pc', 'is_substitute' => true]);
        $this->recipe('Mushroom Soup', ['mushrooms']);

        $rows = collect($this->actingAs($user, 'sanctum')->getJson('/api/recipes?include_match=1')->json('data'))->keyBy(fn ($r) => $r['recipe']['name']);

        $this->assertSame(1, $rows['Apple Pie']['preference']['liked_count']);
        $this->assertSame(1, $rows['Pancit']['preference']['liked_count']);
        $this->assertSame(0, $rows['Pork Stew']['preference']['disliked_count']);          // tofu is only an alternative
        $this->assertSame(0, $rows['Mushroom Soup']['preference']['disliked_count']);      // liked and disliked: counts as a like
        $this->assertSame(1, $rows['Mushroom Soup']['preference']['liked_count']);
    }
}
