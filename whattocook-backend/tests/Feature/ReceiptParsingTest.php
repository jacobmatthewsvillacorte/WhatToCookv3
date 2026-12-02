<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Receipt text parsing (phase R1). The samples are typed the way on-device OCR returns them: one line per receipt
 * row, shouting names, price at the end, store headers and totals around the items. The formats follow real
 * receipts: a simple "qty NAME price" till slip, a Filipino supermarket invoice with glued names and "@ unit price",
 * a department-store slip with product codes, "Buy 1 Take 1" and voided lines, and a weighed-produce slip.
 *
 * Phase R1 states what the parser SHOULD do. Samples the parser does not handle yet are listed in KNOWN_GAPS and
 * skipped with the reason, so the suite stays green and each gap is visible. It is empty now: phase R2 fixed them all.
 */
class ReceiptParsingTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string,string> sample name => what the parser does not do yet (remove the entry once fixed) */
    private const KNOWN_GAPS = [];

    private function parse(string $text): array
    {
        $user = User::factory()->create();
        $result = $this->actingAs($user, 'sanctum')->postJson('/api/pantry-inputs/receipt-text', ['text' => $text])->assertOk()->json();
        $rows = [];
        foreach (['accepted', 'suggested', 'rejected'] as $group) {
            foreach ($result[$group] as $candidate) {
                $rows[strtolower($candidate['name'])] = ['quantity' => $candidate['quantity'], 'unit' => $candidate['unit']];
            }
        }

        return $rows;
    }

    private function skipIfKnownGap(string $sample): void
    {
        if (isset(self::KNOWN_GAPS[$sample])) {
            $this->markTestSkipped(self::KNOWN_GAPS[$sample]);
        }
    }

    public static function samples(): array
    {
        return [
            'simple till slip' => [
                'simple till slip',
                "Green Supermarket\n2 APPLE 1.00\n3 BANANA 1.50\n2 ORANGE 1.20\n1 PEAR 0.75\n2 GRAPES 3.00\n1 STRAWBERRY 2.50\n1 MILK 1.50\n1 CHEESE 2.80\n1 YOGURT 1.20\nTOTAL 27.35\nCASH 30.00\nCHANGE 2.65\n123456789012",
                ['apple' => '2', 'banana' => '3', 'orange' => '2', 'pear' => '1', 'grapes' => '2', 'strawberry' => '1', 'milk' => '1', 'cheese' => '1', 'yogurt' => '1'],
                ['green supermarket', 'total', 'cash', 'change', '123456789012'],
            ],
            'supermarket sales invoice' => [
                'supermarket sales invoice',
                "SAVEMORE MARKET\nBASAK, MANDAUE CITY CEBU PHILIPPINES\nVAT REG TIN#: 207-961-175-00070\nSALES INVOICE\nSI# 08-00036843\nTrans# 1072 0800037004\n12/19/2022 19:44\n1 MYSAN SkyFlakes 60.50\n3 Nissin Eggnog 130 @33.50 100.50\n1 Sprite Can 320ml @34.50 103.50\n1 GAR WhiteBreadRS 62.00\n1 Turon WithLangka 25.00\n17 Item(s)\nBAGGER: 0\nTOTAL DUE PHP 689.75\nBDO ATM 689.75\nCard No.: 483442XXXXXX3488\nAuthCode: 002364\nOrder ID: HOLD0800000002\nVATable Sales 615.85\nVAT Amount 73.90\nZero-Rated Sales 0.00\nVAT-Exempt Sales 0.00",
                ['mysan skyflakes' => '1', 'gar whitebreadrs' => '1', 'turon withlangka' => '1'],
                ['savemore market', 'si# 08-00036843', 'total due php 689.75', 'bdo atm', 'vatable sales', 'vat amount', 'bagger: 0', '17 item(s)'],
            ],
            'department store with product codes' => [
                'department store with product codes',
                "110201 SILVER SWAN SOY SAUCE 1L 52.00 V\n110202 EDEN CHEESE 165G 48.50 V\nBuy 1 Take 1\n110202 EDEN CHEESE 165G 48.50 V\nSUBTOTAL 149.00\n67292 ARIEL PWD 12X70G 129.00 V\n* VOID ITEM *\n67292 ARIEL PWD 12X70G 129.00 V\nSUBTOTAL 149.00",
                ['silver swan soy sauce 1l' => null, 'eden cheese 165g' => null],
                ['110201', '110202', 'subtotal', 'buy 1 take 1', 'void item'],
            ],
            'filipino grocery lines' => [
                'filipino grocery lines',
                "2 PCS EGG LARGE 120.00
PORK LIEMPO 0.750 KG 337.50
1 x Silver Swan Toyo 385ml 28.00
SUBTOTAL 485.50
VAT 12% 52.00",
                ['egg large' => '2', 'pork liempo' => '0.750', 'silver swan toyo 385ml' => '1'],
                ['subtotal', 'vat'],
            ],
            'weighed produce' => [
                'weighed produce',
                "0.842 x 48.00\nSMBU SOLO PAPAYA 40.42\n0.674 x 48.00\nSMBU SOLO PAPAYA 32.35\nSUBTOTAL 72.77\nMOBILE PAYMENT 72.77\nEXP DATE: 03/31\nISSUER NAME: MOBILE PAYMENT\nAUTH CODE: 277870\nCARD NUMBER: 888087169100253\nMEMBER NAME: DESMOND 1 PINEDA\nITEMS PURCHASED: 2",
                ['smbu solo papaya' => '1.516'],
                ['mobile payment', 'exp date', 'issuer name', 'auth code', 'card number', 'member name', 'items purchased'],
            ],
        ];
    }

    #[DataProvider('samples')]
    public function test_items_are_found_with_their_quantities_and_receipt_furniture_is_ignored(string $sample, string $text, array $expected, array $ignored): void
    {
        $this->skipIfKnownGap($sample);
        $rows = $this->parse($text);

        foreach ($expected as $name => $quantity) {
            $this->assertArrayHasKey($name, $rows, "{$sample}: missing item '{$name}'. Got: ".implode(' | ', array_keys($rows)));
            if ($quantity !== null) {
                $this->assertSame($quantity, $rows[$name]['quantity'], "{$sample}: wrong quantity for '{$name}'");
            }
        }
        foreach ($ignored as $name) {
            foreach (array_keys($rows) as $found) {
                $this->assertStringNotContainsString($name, $found, "{$sample}: '{$name}' should have been ignored but became '{$found}'");
            }
        }
    }
}
