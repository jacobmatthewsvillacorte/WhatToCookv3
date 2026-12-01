<?php

namespace App\Services;

class PantryFreshnessService
{
    /**
     * Return a conservative, reviewable estimate when an item has no printed
     * expiry date.  These dates are prompts to check an item, not a claim that
     * it has spoiled.
     */
    public function estimate(string $name, ?string $unit, ?string $storage, string $purchaseSource = 'unknown', ?string $purchaseDate = null, bool $trustPurchaseDate = false): array
    {
        // Editing an existing item: count from the real (past) purchase date, not from today.
        $from = $trustPurchaseDate && $purchaseDate !== null && preg_match('/^\d{4}-\d{2}-\d{2}/', $purchaseDate) && substr($purchaseDate, 0, 10) <= today()->toDateString()
            ? \Carbon\Carbon::parse(substr($purchaseDate, 0, 10))->startOfDay()
            : $this->referenceDate($purchaseDate);
        $text = strtolower($name.' '.$unit);
        $isPackaged = preg_match('/\b(can|canned|pack|packet|sachet|bottle|jar|tuna|sardines|corned|evaporated|condensed)\b/', $text) === 1;

        if ($isPackaged) {
            return $this->estimatedForPackagedItem($purchaseSource, $from);
        }

        if (preg_match('/\b(rice|salt|sugar|flour|dried beans?|lentils|coffee|tea|vinegar|cooking oil)\b/', $text)) {
            // These pantry staples do not become unsafe overnight. Without a
            // printed date, keep them as undated stock instead of inventing an
            // expiry reminder; users can still add a printed date themselves.
            return [
                'expiry_date' => null,
                'review_date' => null,
                'status' => 'fresh',
                'confidence' => 'low',
            ];
        }

        if (preg_match('/\b(pasta|noodles)\b/', $text)) {
            return $this->estimatedForDryGood($purchaseSource, $from);
        }

        // Fresh unpacked purchases get a prompt tomorrow, not immediately on
        // the day they are entered. The scheduled refresh marks them review
        // only once that date arrives.
        return [
            'expiry_date' => $from->copy()->addDay()->toDateString(),
            'review_date' => $from->copy()->addDay()->toDateString(),
            'status' => 'fresh',
            'confidence' => $storage === 'refrigerated' ? 'medium' : 'low',
        ];
    }

    /**
     * The date "today" means for the person using the app. The server runs on UTC, which is 8 hours behind the
     * Philippines, so between midnight and 8 am there "tomorrow" on the server is still today for the user.
     * The app sends the date it bought the item (its own local today); trust it only when it is within a day of
     * the server's date, otherwise (a back-dated purchase, or no date) use the server's date.
     */
    public function referenceDate(?string $localDate): \Carbon\CarbonInterface
    {
        $serverToday = today();
        if ($localDate !== null && preg_match('/^\d{4}-\d{2}-\d{2}/', $localDate)) {
            $candidate = \Carbon\Carbon::parse(substr($localDate, 0, 10))->startOfDay();
            if (abs($candidate->diffInDays($serverToday, false)) <= 1) {
                return $candidate;
            }
        }

        return $serverToday;
    }

    private function estimatedForPackagedItem(string $purchaseSource, \Carbon\CarbonInterface $from): array
    {
        $months = $purchaseSource === 'sari_sari_store' ? 6 : 12;
        $reviewMonths = $purchaseSource === 'sari_sari_store' ? 1 : max(1, $months - 2);

        return [
            'expiry_date' => $from->copy()->addMonths($months)->toDateString(),
            'review_date' => $from->copy()->addMonths($reviewMonths)->toDateString(),
            'status' => 'fresh',
            // Without the printed label, estimates must remain explicitly low confidence.
            'confidence' => 'low',
        ];
    }

    private function estimatedForDryGood(string $purchaseSource, \Carbon\CarbonInterface $from): array
    {
        $months = $purchaseSource === 'sari_sari_store' ? 3 : 6;

        return [
            'expiry_date' => $from->copy()->addMonths($months)->toDateString(),
            'review_date' => $from->copy()->addMonths(max(1, $months - 1))->toDateString(),
            'status' => 'fresh',
            'confidence' => 'low',
        ];
    }
}
