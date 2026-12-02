<?php

namespace Tests\Feature;

use App\Models\IngredientCatalog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Receipt scan, phase R3: a product name on a receipt ("SILVER SWAN TOYO 385ML") is matched to a catalog ingredient
 * when a catalog name or alias appears in it as whole words. The match is only ever a suggestion (status "suggested")
 * with match_confidence "medium"; an exact catalog name is "high"; anything else stays rejected with "none".
 */
class ReceiptCatalogMatchTest extends TestCase
{
    use RefreshDatabase;

    /** The recipe seeder adds these to the real catalog; tests start with the small base list, so add them here. */
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['pork' => [], 'pork belly' => ['liempo'], 'tomato sauce' => [], 'bell peppers' => []] as $name => $aliases) {
            IngredientCatalog::updateOrCreate(['canonical_name' => $name], ['aliases' => $aliases, 'category' => 'test', 'is_approved' => true]);
        }
    }

    /** Two priced lines make the text a printed receipt, so every sample line is a priced one. */
    private function scan(string $item): array
    {
        $user = User::factory()->create();
        $result = $this->actingAs($user, 'sanctum')
            ->postJson('/api/pantry-inputs/receipt-text', ['text' => "1 {$item} 52.00\n1 rice 60.00"])
            ->assertOk()->json();

        foreach (['accepted', 'suggested', 'rejected'] as $group) {
            foreach ($result[$group] as $candidate) {
                if (strtolower($candidate['name']) === strtolower($item)) {
                    return $candidate;
                }
            }
        }
        $this->fail("'{$item}' was not returned as a candidate");
    }

    public static function suggestedMatches(): array
    {
        return [
            'brand and size around a Filipino alias' => ['silver swan toyo 385ml', 'soy sauce'],
            'brand and size around a catalog name' => ['eden cheese 165g', 'cheese'],
            'alias beats the shorter generic word' => ['pork liempo', 'pork belly'],
            'longest catalog name wins' => ['del monte tomato sauce 200g', 'tomato sauce'],
            'plural on the receipt' => ['large eggs', 'eggs'],
            'singular on the receipt' => ['green bell pepper', 'bell peppers'],
        ];
    }

    #[DataProvider('suggestedMatches')]
    public function test_a_product_name_is_suggested_as_the_catalog_ingredient_inside_it(string $product, string $canonical): void
    {
        $candidate = $this->scan($product);

        $this->assertSame('suggested', $candidate['status']);
        $this->assertSame($canonical, $candidate['suggestion']['canonical_name']);
        $this->assertSame('medium', $candidate['match_confidence']);
    }

    public static function notFoods(): array
    {
        return [
            'a word that only contains a catalog word' => ['nissin eggnog 130'],
            'baby oil is not cooking oil' => ['johnson baby oil 200ml'],
            'laundry product' => ['ariel detergent powder 70g'],
            'no catalog word at all' => ['kewpie mayonnaise 220ml'],
        ];
    }

    #[DataProvider('notFoods')]
    public function test_non_food_and_unknown_products_stay_rejected(string $product): void
    {
        $candidate = $this->scan($product);

        $this->assertSame('rejected', $candidate['status']);
        $this->assertSame('none', $candidate['match_confidence']);
    }

    public function test_an_exact_catalog_name_has_high_confidence(): void
    {
        $candidate = $this->scan('milk');

        $this->assertSame('accepted', $candidate['status']);
        $this->assertSame('high', $candidate['match_confidence']);
    }
}
