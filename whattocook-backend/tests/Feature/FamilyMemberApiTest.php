<?php

namespace Tests\Feature;

use App\Models\PantryItem;
use App\Models\ShoppingList;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FamilyMemberApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_registered_user_can_join_a_household_with_its_invite_code(): void
    {
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $family = $this->actingAs($owner, 'sanctum')->postJson('/api/families', ['name' => 'Santos Family'])
            ->assertCreated()->json();

        $this->actingAs($member, 'sanctum')->postJson('/api/families/join', ['join_code' => $family['join_code']])
            ->assertCreated()->assertJsonPath('family.id', $family['id'])->assertJsonPath('joined', true);
        $this->assertDatabaseHas('family_members', ['family_id' => $family['id'], 'user_id' => $member->id, 'role' => 'member']);
        $this->assertDatabaseHas('household_profiles', ['family_id' => $family['id'], 'user_id' => $member->id, 'name' => $member->name]);
    }

    public function test_an_owner_can_remove_a_registered_member_but_not_themself(): void
    {
        $owner = User::factory()->create();
        $member = User::factory()->create();

        $family = $this->actingAs($owner, 'sanctum')
            ->postJson('/api/families', ['name' => 'Santos Household'])
            ->assertCreated()
            ->json();

        $invitation = $this->actingAs($owner, 'sanctum')
            ->postJson("/api/families/{$family['id']}/members", [
                'email' => $member->email,
                'role' => 'member',
            ])
            ->assertCreated()->json('invitation');

        $this->actingAs($member, 'sanctum')
            ->postJson("/api/family-invitations/{$invitation['id']}/accept")
            ->assertOk();
        $this->assertDatabaseHas('household_profiles', [
            'family_id' => $family['id'],
            'user_id' => $member->id,
        ]);

        $this->actingAs($owner, 'sanctum')
            ->deleteJson("/api/families/{$family['id']}/members/{$member->id}")
            ->assertNoContent();

        $this->assertDatabaseMissing('family_members', [
            'family_id' => $family['id'],
            'user_id' => $member->id,
        ]);
        $this->assertDatabaseMissing('household_profiles', [
            'family_id' => $family['id'],
            'user_id' => $member->id,
        ]);

        $this->actingAs($owner, 'sanctum')
            ->deleteJson("/api/families/{$family['id']}/members/{$owner->id}")
            ->assertStatus(422);
    }

    public function test_a_member_can_leave_without_deleting_shared_pantry_or_shopping_list_data(): void
    {
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $family = $this->actingAs($owner, 'sanctum')->postJson('/api/families', ['name' => 'Shared Home'])->assertCreated()->json();
        $invitation = $this->actingAs($owner, 'sanctum')->postJson("/api/families/{$family['id']}/members", [
            'email' => $member->email, 'role' => 'member',
        ])->assertCreated()->json('invitation');
        $this->actingAs($member, 'sanctum')->postJson("/api/family-invitations/{$invitation['id']}/accept")->assertOk();

        $pantryItem = PantryItem::create([
            'user_id' => $owner->id, 'family_id' => $family['id'], 'name' => 'Shared Rice',
            'quantity' => '2', 'quantity_value' => 2, 'unit' => 'kg',
        ]);
        $shoppingItem = ShoppingList::create([
            'user_id' => $owner->id, 'family_id' => $family['id'], 'ingredient_name' => 'Shared Beans',
            'quantity' => '1', 'unit' => 'pack',
        ]);

        $this->actingAs($member, 'sanctum')->deleteJson("/api/families/{$family['id']}/leave")
            ->assertOk()
            ->assertJsonPath('message', 'You left the household. Shared pantry and shopping-list data remain with the household.');

        $this->assertDatabaseMissing('family_members', ['family_id' => $family['id'], 'user_id' => $member->id]);
        $this->assertDatabaseMissing('household_profiles', ['family_id' => $family['id'], 'user_id' => $member->id]);
        $this->assertDatabaseHas('pantry_items', ['id' => $pantryItem->id, 'family_id' => $family['id']]);
        $this->assertDatabaseHas('shopping_lists', ['id' => $shoppingItem->id, 'family_id' => $family['id']]);

        $this->actingAs($member, 'sanctum')->getJson('/api/families')->assertOk()->assertJsonCount(0);
        $this->actingAs($member, 'sanctum')->getJson("/api/families/{$family['id']}")->assertForbidden();
    }

    public function test_non_members_cannot_leave_a_household(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $family = $this->actingAs($owner, 'sanctum')->postJson('/api/families', ['name' => 'Private Home'])->assertCreated()->json();

        $this->actingAs($other, 'sanctum')->deleteJson("/api/families/{$family['id']}/leave")->assertForbidden();
        $this->assertDatabaseHas('family_members', ['family_id' => $family['id'], 'user_id' => $owner->id]);
    }

    public function test_the_last_owner_cannot_leave_or_dissolve_the_household(): void
    {
        $owner = User::factory()->create();
        $family = $this->actingAs($owner, 'sanctum')->postJson('/api/families', ['name' => 'Owner Home'])->assertCreated()->json();

        $this->actingAs($owner, 'sanctum')->deleteJson("/api/families/{$family['id']}/leave")
            ->assertStatus(422)
            ->assertJsonPath('message', 'The household owner cannot leave until ownership can be transferred.');

        $this->assertDatabaseHas('family_members', ['family_id' => $family['id'], 'user_id' => $owner->id]);
        $this->assertDatabaseHas('families', ['id' => $family['id'], 'owner_id' => $owner->id]);
    }

    public function test_pending_invitees_cannot_access_or_write_family_data_until_acceptance(): void
    {
        $owner = User::factory()->create();
        $invitee = User::factory()->create();
        $family = $this->actingAs($owner, 'sanctum')->postJson('/api/families', ['name' => 'Santos Household'])->json();
        $invitation = $this->actingAs($owner, 'sanctum')->postJson("/api/families/{$family['id']}/members", [
            'email' => $invitee->email,
            'role' => 'member',
        ])->assertCreated()->json('invitation');

        $this->actingAs($invitee, 'sanctum')->getJson("/api/families/{$family['id']}")->assertForbidden();
        $this->actingAs($invitee, 'sanctum')->postJson('/api/pantry', [
            'name' => 'Rice', 'quantity' => 1, 'unit' => 'kg', 'family_id' => $family['id'],
        ])->assertForbidden();
        $this->actingAs($invitee, 'sanctum')->postJson('/api/families/join', ['join_code' => $family['join_code']])->assertForbidden();

        $this->actingAs($invitee, 'sanctum')->postJson("/api/family-invitations/{$invitation['id']}/accept")
            ->assertOk();
        $this->actingAs($invitee, 'sanctum')->getJson("/api/families/{$family['id']}")->assertOk();
    }

    public function test_only_the_invited_user_can_decline_a_pending_invitation(): void
    {
        $owner = User::factory()->create();
        $invitee = User::factory()->create();
        $other = User::factory()->create();
        $family = $this->actingAs($owner, 'sanctum')->postJson('/api/families', ['name' => 'Decline Household'])->json();
        $invitation = $this->actingAs($owner, 'sanctum')->postJson("/api/families/{$family['id']}/members", [
            'email' => $invitee->email,
            'role' => 'member',
        ])->assertCreated()->json('invitation');

        $this->actingAs($other, 'sanctum')->deleteJson("/api/family-invitations/{$invitation['id']}")->assertForbidden();
        $this->assertDatabaseHas('family_members', ['id' => $invitation['id'], 'status' => 'pending']);

        $this->actingAs($invitee, 'sanctum')->deleteJson("/api/family-invitations/{$invitation['id']}")
            ->assertOk()->assertJsonPath('message', 'Invitation declined.');
        $this->assertDatabaseMissing('family_members', ['id' => $invitation['id']]);
        $this->actingAs($invitee, 'sanctum')->getJson('/api/family-invitations')
            ->assertOk()->assertJsonCount(0, 'invitations');
    }
}
