<?php

namespace App\Services;

use App\Models\MealPlan;
use App\Models\Recipe;
use Illuminate\Support\Collection;

/**
 * How many dishes a meal needs and how much of each to cook (settings: config/meal_portions.php).
 *
 * - A dish is an ulam (protein), a vegetable dish or a soup (sabaw).
 * - A "complete" dish has protein and vegetables in the one pot (sinigang, tinola, nilaga): it can carry a small
 *   meal on its own, so one fewer dish is suggested.
 * - Each dish is cooked for a SHARE of the people's portions, so a meal with 3 dishes does not make 3 full batches.
 *   Rice has its own rule and is not part of this.
 *
 * Amounts are approximate suggestions, never medical or exact nutrition advice.
 */
class MealStructurePlanner
{
    /** Whole words only: "egg" is not "eggplant". */
    private const PROTEIN = '/\b(chicken|pork|beef|carabao|kalabaw|oxtail|liver|ham|bacon|longganisa|tocino|tapa|bagnet|lechon|chorizo|sausage|hotdog|meat|fish|bangus|milkfish|tilapia|salmon|tuna|sardines?|galunggong|dilis|tinapa|squid|pusit|crabs?|alimango|shrimps?|prawns?|hipon|eggs?|tofu|tokwa|monggo|mung beans?|lentils?|chickpeas?)\b/u';

    /** A seasoning, paste or stock made from a protein is not the protein: fish sauce, shrimp paste, chicken broth. */
    private const NOT_PROTEIN = '/\b(sauce|paste|patis|bagoong|broth|stock|cubes?|bouillon|powder|oil|vinegar|flakes|crackers?)\b/u';

    public function __construct(private readonly LowSugarMealPolicy $policy = new LowSugarMealPolicy()) {}

    /** The dish has a real protein ingredient (not just fish sauce, shrimp paste or a stock cube). */
    public function hasProtein(Recipe $recipe): bool
    {
        return $recipe->ingredients->pluck('name')->contains(function ($name) {
            $name = mb_strtolower((string) $name);

            return preg_match(self::PROTEIN, $name) === 1 && preg_match(self::NOT_PROTEIN, $name) !== 1;
        });
    }

    /** @return 'soup'|'vegetable'|'ulam' */
    public function role(Recipe $recipe): string
    {
        $name = mb_strtolower((string) $recipe->name);
        foreach (config('meal_portions.soup_words', []) as $word) {
            if (str_contains($name, $word)) {
                return 'soup';
            }
        }
        if ($this->policy->hasVegetable($recipe) && ! $this->hasProtein($recipe)) {
            return 'vegetable';
        }

        return 'ulam';
    }

    /** Protein and vegetables in the one pot, such as sinigang or tinola. */
    public function isComplete(Recipe $recipe): bool
    {
        return $this->hasProtein($recipe) && $this->policy->hasVegetable($recipe);
    }

    /** How many dishes to suggest for this many adult portions, given the main dish. */
    public function recommendedDishCount(float $equivalents, ?Recipe $main = null): int
    {
        $count = 1;
        foreach (config('meal_portions.dishes_by_people', [2 => 1, 7 => 2, PHP_INT_MAX => 3]) as $upTo => $dishes) {
            if ($equivalents <= $upTo) {
                $count = $dishes;
                break;
            }
        }
        if ($main && $this->isComplete($main)) {
            $count = max(1, $count - 1);
            if ($equivalents >= (int) config('meal_portions.big_group_from_people', 8)) {
                $count = max($count, (int) config('meal_portions.complete_dish_minimum_for_big_groups', 2));
            }
        }

        return $this->clamp($count);
    }

    /** The share of the people's portions a dish of this kind is cooked for in a meal with $count dishes. */
    public function shareFor(string $role, int $count): float
    {
        $shares = config("meal_portions.shares.{$role}", config('meal_portions.shares.ulam'));

        return (float) ($shares[$this->clamp($count)] ?? 1.0);
    }

    /**
     * The kinds of dish to add next to $main so the meal is balanced: vegetables first if the main has none,
     * protein if it has none, then a soup, then another ulam.
     *
     * @return array<int, 'soup'|'vegetable'|'ulam'>
     */
    public function wantedRoles(Recipe $main, int $count): array
    {
        $hasProtein = $this->hasProtein($main);
        $hasVegetable = $this->policy->hasVegetable($main);
        $hasSoup = $this->role($main) === 'soup';
        $wanted = [];
        for ($i = 1; $i < $this->clamp($count); $i++) {
            if (! $hasVegetable) {
                $wanted[] = 'vegetable';
                $hasVegetable = true;
            } elseif (! $hasProtein) {
                $wanted[] = 'ulam';
                $hasProtein = true;
            } elseif (! $hasSoup) {
                $wanted[] = 'soup';
                $hasSoup = true;
            } else {
                $wanted[] = 'ulam';
            }
        }

        return $wanted;
    }

    /**
     * The dishes of one meal slot (scheduled and cooked ones; drafts belong to a batch under review), main dish first.
     * Personal slots are the user's own; household slots are the household's.
     *
     * @return Collection<int, MealPlan>
     */
    public function slotPlans(int $userId, ?int $familyId, string $date, string $mealType, bool $lock = false): Collection
    {
        return MealPlan::query()
            ->where('status', '!=', 'draft')
            ->when($familyId, fn ($query) => $query->where('family_id', $familyId), fn ($query) => $query->whereNull('family_id')->where('user_id', $userId))
            ->whereDate('planned_date', $date)
            ->where('meal_type', $mealType)
            ->with('recipe.ingredients')
            ->orderBy('dish_order')->orderBy('id')
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->get();
    }

    /** After a dish is added, removed, moved or edited: number the slot's dishes 1..n and give each its share. */
    public function rebalanceSlot(int $userId, ?int $familyId, string $date, string $mealType): void
    {
        $plans = $this->slotPlans($userId, $familyId, $date, $mealType);
        foreach ($plans->values() as $index => $plan) {
            if ((int) $plan->dish_order !== $index + 1) {
                $plan->forceFill(['dish_order' => $index + 1])->save();
            }
        }
        $this->rebalance($plans);
    }

    /**
     * Sets each dish's share for the dishes of ONE meal slot (the caller passes only that slot's plans). A dish the
     * cook set by hand (portion_custom) keeps its amount. A single dish keeps share null, which means 1 (as before).
     *
     * @param  Collection<int, MealPlan>  $plans
     */
    public function rebalance(Collection $plans): void
    {
        $dishes = $plans->filter(fn ($plan) => $plan->completed_at === null)->sortBy('dish_order')->values();
        $count = $plans->count();
        foreach ($dishes as $plan) {
            if ($plan->portion_custom) {
                continue;
            }
            $share = $count > 1 && $plan->recipe ? $this->shareFor($this->role($plan->recipe), $count) : null;
            if ($plan->portion_share === null ? $share !== null : $share === null || (float) $plan->portion_share !== $share) {
                $plan->forceFill(['portion_share' => $share])->save();
            }
        }
    }

    /**
     * A short, plain verdict on one meal slot for the planner screen.
     *
     * @param  Collection<int, MealPlan>  $plans  the slot's dishes
     * @return array{status: 'ok'|'light'|'many'|'custom', message: string, recommended: int, dishes: int}
     */
    public function balance(float $equivalents, Collection $plans): array
    {
        $dishes = $plans->count();
        $people = max(1, (int) round($equivalents));
        $main = $plans->sortBy('dish_order')->first()?->recipe;
        $recommended = $this->recommendedDishCount($equivalents, $main);
        $label = $people === 1 ? '1 person' : "{$people} people";
        [$low, $high] = config('meal_portions.custom_amount_range', [0.5, 1.6]);
        $off = $plans->first(function ($plan) use ($low, $high, $dishes) {
            if (! $plan->portion_custom || ! $plan->recipe) {
                return false;
            }
            // A single dish is cooked for everyone (share 1); several dishes have a suggested share per kind.
            $suggested = $dishes > 1 ? $this->shareFor($this->role($plan->recipe), $dishes) : 1.0;

            return $suggested > 0 && ((float) $plan->portion_share / $suggested < $low || (float) $plan->portion_share / $suggested > $high);
        });

        if ($dishes < $recommended) {
            return ['status' => 'light', 'recommended' => $recommended, 'dishes' => $dishes, 'message' => "A little light for {$label}: consider adding a dish."];
        }
        if ($dishes > $recommended + 1) {
            return ['status' => 'many', 'recommended' => $recommended, 'dishes' => $dishes, 'message' => "{$dishes} dishes for {$label} may leave leftovers."];
        }
        if ($off) {
            return ['status' => 'custom', 'recommended' => $recommended, 'dishes' => $dishes, 'message' => 'One dish has a custom amount that is far from the suggestion. Check it is enough (or not too much).'];
        }

        return ['status' => 'ok', 'recommended' => $recommended, 'dishes' => $dishes, 'message' => "Enough for {$label}."];
    }

    private function clamp(int $count): int
    {
        return max(1, min((int) config('meal_portions.max_dishes', 4), $count));
    }
}
