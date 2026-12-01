<?php

namespace Tests\Feature;

use App\Models\IngredientCatalog;
use App\Models\PantryItem;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The server clock is UTC, which is 8 hours behind the Philippines. Between midnight and 8 am there, the
 * server's "tomorrow" is still the user's today, so "Still fresh" used to set an expiry that was still today
 * and the button never went away. These tests replay exactly that moment: 20:30 UTC on 30 Nov = 04:30 on 1 Dec.
 */
class PantryLocalDateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-30 20:30:00');   // UTC; it is 4:30 am on 1 December for the user
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function item(User $user, string $expiry): PantryItem
    {
        return PantryItem::create(['user_id' => $user->id, 'name' => 'Mung beans', 'quantity' => '1', 'quantity_value' => 1, 'unit' => 'cup', 'expiry_date' => $expiry, 'freshness_status' => 'fresh', 'freshness_review_date' => $expiry]);
    }

    public function test_still_fresh_sets_the_expiry_to_the_users_tomorrow_not_the_servers(): void
    {
        $user = User::factory()->create();
        $item = $this->item($user, '2026-12-01');                          // expires "today" for the user

        $response = $this->actingAs($user, 'sanctum')->patchJson("/api/pantry/{$item->id}/freshness", ['action' => 'still_fresh', 'local_date' => '2026-12-01'])->assertOk();

        $this->assertStringStartsWith('2026-12-02', (string) $response->json('item.expiry_date'));   // not 2026-12-01 again
        $this->assertSame('2026-12-02', $item->fresh()->expiry_date->toDateString());
        $this->assertSame('2026-12-02', $item->fresh()->freshness_review_date->toDateString());
    }

    public function test_an_old_app_that_sends_no_date_still_works_with_the_server_date(): void
    {
        $user = User::factory()->create();
        $item = $this->item($user, '2026-11-30');

        $this->actingAs($user, 'sanctum')->patchJson("/api/pantry/{$item->id}/freshness", ['action' => 'still_fresh'])->assertOk();

        $this->assertSame('2026-12-01', $item->fresh()->expiry_date->toDateString());
    }

    public function test_a_made_up_date_far_from_the_server_date_is_ignored(): void
    {
        $user = User::factory()->create();
        $item = $this->item($user, '2026-11-30');

        $this->actingAs($user, 'sanctum')->patchJson("/api/pantry/{$item->id}/freshness", ['action' => 'still_fresh', 'local_date' => '2031-01-01'])->assertOk();

        $this->assertSame('2026-12-01', $item->fresh()->expiry_date->toDateString());   // server's own tomorrow, not 2031
    }

    public function test_something_that_expired_before_the_users_today_cannot_be_marked_fresh(): void
    {
        $user = User::factory()->create();
        $item = $this->item($user, '2026-11-30');                          // yesterday for the user (it is 1 Dec there)

        $this->actingAs($user, 'sanctum')->patchJson("/api/pantry/{$item->id}/freshness", ['action' => 'still_fresh', 'local_date' => '2026-12-01'])->assertUnprocessable();
    }

    public function test_a_new_fresh_item_without_a_printed_date_expires_on_the_users_tomorrow(): void
    {
        $user = User::factory()->create();
        IngredientCatalog::create(['canonical_name' => 'mung beans', 'aliases' => [], 'category' => 'test', 'is_approved' => true, 'default_units' => ['cup']]);

        $this->actingAs($user, 'sanctum')->postJson('/api/pantry', [
            'name' => 'mung beans', 'quantity' => '1', 'unit' => 'cup', 'storage_type' => 'room_temperature', 'purchase_date' => '2026-12-01',
        ])->assertCreated();

        $this->assertSame('2026-12-02', PantryItem::where('user_id', $user->id)->first()->expiry_date->toDateString());   // not 12-01 = "today"
    }

    public function test_a_back_dated_purchase_does_not_move_the_estimate_into_the_past(): void
    {
        $user = User::factory()->create();
        IngredientCatalog::create(['canonical_name' => 'mung beans', 'aliases' => [], 'category' => 'test', 'is_approved' => true, 'default_units' => ['cup']]);

        $this->actingAs($user, 'sanctum')->postJson('/api/pantry', [
            'name' => 'mung beans', 'quantity' => '1', 'unit' => 'cup', 'storage_type' => 'room_temperature', 'purchase_date' => '2026-11-10',
        ])->assertCreated();

        $this->assertSame('2026-12-01', PantryItem::where('user_id', $user->id)->first()->expiry_date->toDateString());   // server tomorrow, never already past
    }

    public function test_editing_an_item_counts_its_estimated_expiry_from_the_real_purchase_date(): void
    {
        $user = User::factory()->create();
        $item = PantryItem::create(['user_id' => $user->id, 'name' => 'Tuna', 'quantity' => '2', 'quantity_value' => 2, 'unit' => 'can', 'purchase_date' => '2026-10-01', 'expiry_date' => null, 'freshness_status' => 'fresh', 'storage_type' => 'room_temperature']);

        $this->actingAs($user, 'sanctum')->putJson("/api/pantry/{$item->id}", ['name' => 'Canned tuna'])->assertOk();

        $this->assertSame('2027-10-01', $item->fresh()->expiry_date->toDateString());   // 12 months from 1 Oct, not from today
    }
}
