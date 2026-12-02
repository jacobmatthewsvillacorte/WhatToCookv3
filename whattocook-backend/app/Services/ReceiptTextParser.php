<?php

namespace App\Services;

/**
 * Turns the text of a printed receipt (as on-device OCR returns it) into item rows.
 *
 * A row is ['name' => 'eden cheese 165g', 'quantity_text' => '2'] or ['name' => 'papaya', 'quantity_text' => '0.842 kg'].
 * The caller turns each row into a pantry candidate; this class knows nothing about the ingredient catalog.
 *
 * A receipt line that is an item always ends with a price. Store names, dates, card and invoice numbers do not,
 * so on a priced receipt they are dropped without a list of every possible header. Lines that do end with a price
 * but are not items (totals, VAT, payment, promos) are removed by NOT_ITEMS.
 */
class ReceiptTextParser
{
    private const UNITS = 'kg|g|grams?|ml|l|lit(?:er|re)?s?|pcs?|pieces?|packs?|cans?|bottles?|boxes?';

    private const PRICE = '\d[\d,]*\.\d{2}';

    /** Lines that end with a price but are money, tax or a promo, not something bought. */
    private const NOT_ITEMS = '/^(?:sub\s*total|total|change|cash|vat(?:able)?|zero|discount|tender|balance|amount|payment|mobile|bdo|atm|gcash|maya|visa|master|credit|debit|card|promo|savings|less|net|tax|buy\s+\d+\s+take|items?\s+purchased)\b/i';

    /** At least two lines that end with a price such as 52.00 means a real receipt, not a typed shopping list. */
    public function isPricedReceipt(string $text): bool
    {
        $priced = array_filter($this->lines($text), fn (string $line) => $this->endsWithPrice($line));

        return count($priced) >= 2;
    }

    /** @return list<array{name: string, quantity_text: string}> */
    public function parse(string $text): array
    {
        $rows = [];
        $pendingWeight = null;
        $nextLineIsVoided = false;

        foreach ($this->lines($text) as $line) {
            if ($weight = $this->weightFromWeighedLine($line)) {
                $pendingWeight = $weight;
                continue;
            }
            if (preg_match('/^[\W_]*void\b/i', $line)) {
                $nextLineIsVoided = true;
                continue;
            }
            if (! $this->endsWithPrice($line) || preg_match(self::NOT_ITEMS, $line)) {
                continue;
            }

            $row = $this->itemRow($line, $pendingWeight);
            $pendingWeight = null;
            if ($row === null) {
                continue;
            }
            if ($nextLineIsVoided) {
                $rows = $this->withoutLastRowNamed($rows, $row['name']);
                $nextLineIsVoided = false;
                continue;
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /** @return list<string> */
    private function lines(string $text): array
    {
        $lines = array_map(fn (string $line) => trim(preg_replace('/\s+/', ' ', $line) ?? ''), preg_split('/\r\n|\r|\n/', strtolower($text)) ?: []);

        return array_values(array_filter($lines, fn (string $line) => $line !== ''));
    }

    private function endsWithPrice(string $line): bool
    {
        return preg_match($this->trailingPricePattern(), $line) === 1;
    }

    /** A price, an "@ unit price" or a price followed by a tax flag letter ("52.00 v"), at the end of the line. */
    private function trailingPricePattern(): string
    {
        return '/\s*@?\s*(?:php|₱)?\s*'.self::PRICE.'(?:\s+[a-z*])?$/u';
    }

    private function withoutTrailingPrices(string $line): string
    {
        while (preg_match($this->trailingPricePattern(), $line)) {
            $line = preg_replace($this->trailingPricePattern(), '', $line);
        }

        return trim($line);
    }

    /** "0.842 x 48.00" means 0.842 kg at 48.00 per kg; the item's name is on the next line. */
    private function weightFromWeighedLine(string $line): ?string
    {
        if (preg_match('/^(\d+\.\d{2,3})\s*(kg|g)?\s*[x@]\s*'.self::PRICE.'$/', $line, $match)) {
            return $match[1].' '.(($match[2] ?? '') ?: 'kg');
        }

        return null;
    }

    /** @return array{name: string, quantity_text: string}|null */
    private function itemRow(string $line, ?string $pendingWeight): ?array
    {
        $text = $this->withoutTrailingPrices($line);
        $text = preg_replace('/^\d{5,}\s+/', '', $text) ?? $text; // a 5 or more digit product code is not a quantity

        $quantityText = null;
        $quantity = '/^(\d+(?:\.\d+)?)(?:\s+|(?=(?:'.self::UNITS.')\b))(?:x\b\s*)?(?:('.self::UNITS.')\b\s*)?/';
        if (preg_match($quantity, $text, $match)) {
            $quantityText = trim($match[1].' '.($match[2] ?? ''));
            $text = substr($text, strlen($match[0]));
        }

        $text = trim(preg_replace('/^[#*+\-\s]+/', '', $text) ?? $text);
        if (preg_match('/^(.+?)\s+(\d+\.\d{2,3})\s*(kg|g)$/', $text, $match)) { // "pork liempo 0.750 kg"
            $text = $match[1];
            $quantityText ??= $match[2].' '.$match[3];
        }

        if (preg_match_all('/[a-z]/', $text) < 2) {
            return null;
        }

        return ['name' => $text, 'quantity_text' => $quantityText ?? $pendingWeight ?? '1'];
    }

    /**
     * @param  list<array{name: string, quantity_text: string}>  $rows
     * @return list<array{name: string, quantity_text: string}>
     */
    private function withoutLastRowNamed(array $rows, string $name): array
    {
        for ($i = count($rows) - 1; $i >= 0; $i--) {
            if ($rows[$i]['name'] === $name) {
                unset($rows[$i]);
                break;
            }
        }

        return array_values($rows);
    }
}
