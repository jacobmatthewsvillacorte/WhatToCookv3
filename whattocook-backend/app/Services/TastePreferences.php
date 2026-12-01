<?php

namespace App\Services;

use App\Models\Recipe;
use Illuminate\Support\Collection;

/**
 * Soft taste preferences (likes / dislikes). Unlike allergies these never hide a recipe:
 * a liked food moves a recipe up and a disliked food moves it down, and the card says why.
 */
class TastePreferences
{
    public const LIKE_POINTS = 5;
    public const DISLIKE_POINTS = 15;

    /** @var array<int,string> */
    private array $likes;
    /** @var array<int,string> */
    private array $dislikes;

    /** @param Collection<int,mixed> $profiles Profile or HouseholdProfile rows */
    public function __construct(Collection $profiles, private readonly bool $revealTerms = true)
    {
        $this->likes = $this->terms($profiles, 'likes');
        $this->dislikes = $this->terms($profiles, 'dislikes');
    }

    public function isEmpty(): bool
    {
        return $this->likes === [] && $this->dislikes === [];
    }

    /** @return array{liked: array<int,string>, disliked: array<int,string>} the matching terms */
    public function match(Recipe $recipe): array
    {
        // "Or use tofu" alternatives are not what the dish is made of, so they never count.
        $text = collect([$recipe->name])
            ->merge($recipe->ingredients->reject(fn ($ingredient) => $ingredient->is_substitute)->pluck('name'))
            ->map(fn ($v) => self::normalise((string) $v))->all();
        $has = fn (string $term) => collect($text)->contains(fn (string $t) => (bool) preg_match('/(?<!\p{L})'.preg_quote(self::normalise($term), '/').'(?!\p{L})/u', $t));
        $likedNormal = array_map(fn ($term) => self::normalise($term), $this->likes);

        return [
            'liked' => array_values(array_filter($this->likes, $has)),
            // A food someone both likes and dislikes (two members) counts as a like, so it is not punished.
            'disliked' => array_values(array_filter($this->dislikes, fn ($term) => $has($term) && ! in_array(self::normalise($term), $likedNormal, true))),
        ];
    }

    /**
     * What a card shows. In a household the food names stay private (members choose what to share),
     * so only the counts are sent and the app says "someone likes / dislikes this".
     */
    public function forCard(array $match): array
    {
        return [
            'liked' => $this->revealTerms ? $match['liked'] : [],
            'disliked' => $this->revealTerms ? $match['disliked'] : [],
            'liked_count' => count($match['liked']),
            'disliked_count' => count($match['disliked']),
        ];
    }

    /** Points added to a recipe's match percentage when ranking. */
    public function adjustment(array $match): int
    {
        return min(3, count($match['liked'])) * self::LIKE_POINTS - min(3, count($match['disliked'])) * self::DISLIKE_POINTS;
    }

    /** Lower-case and single-word-plural to singular, so "Mushrooms" matches "mushroom" either way round. */
    private static function normalise(string $text): string
    {
        $text = mb_strtolower(trim($text));

        // berries -> berry; tomatoes/dishes/boxes -> tomato/dish/box (only after o, s, x, z, ch, sh); apples/noodles -> apple/noodle.
        return preg_replace(
            ['/(\p{L}{2})ies(?!\p{L})/u', '/(\p{L}{2}(?:o|s|x|z|ch|sh))es(?!\p{L})/u', '/(\p{L}{2}[^s\P{L}])s(?!\p{L})/u'],
            ['$1y', '$1', '$1'],
            $text,
        ) ?? $text;
    }

    private function terms(Collection $profiles, string $field): array
    {
        return $profiles->flatMap(fn ($p) => $p->{$field} ?? [])
            ->map(fn ($v) => mb_strtolower(trim((string) $v)))
            ->filter(fn ($v) => mb_strlen($v) >= 2)
            ->unique()->values()->all();
    }
}
