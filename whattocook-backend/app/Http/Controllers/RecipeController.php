<?php

namespace App\Http\Controllers;

use App\Models\Family;
use App\Models\FamilyMember;
use App\Models\HouseholdProfile;
use App\Models\PantryItem;
use App\Models\Profile;
use App\Models\Recipe;
use App\Services\RecipeMatcher;
use App\Services\RecipeNutritionService;
use App\Services\UsdaFoodDataService;
use App\Services\FoodSafetyTaxonomy;
use App\Services\MealInsights;
use App\Services\TastePreferences;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

class RecipeController extends Controller
{
    use \App\Http\Controllers\Concerns\AuthorisesFamilyAccess;
    use \App\Http\Controllers\Concerns\PlansForHousehold;

    public function __construct(
        private readonly FoodSafetyTaxonomy $foodSafety,
        private readonly MealInsights $insights,
    ) {}
    public function match(Request $request, Recipe $recipe, RecipeMatcher $matcher)
    {
        $familyId = $request->validate(['family_id' => 'nullable|integer|exists:families,id'])['family_id'] ?? null;
        $this->canUseFamily($request, $familyId);

        return response()->json($matcher->match($recipe->load('ingredients'), $this->pantryFor($request, $familyId), null, $this->swapBlockedTerms($request, $familyId)));
    }

    public function recommendations(Request $request, RecipeMatcher $matcher)
    {
        $input = $request->validate([
            'family_id' => 'nullable|integer|exists:families,id',
            // The device's local date: the server runs on UTC, so "expires tomorrow" must be
            // counted from the user's calendar day (same reason planned_date comes from the app).
            'today' => 'nullable|date_format:Y-m-d',
        ]);
        $familyId = $input['family_id'] ?? null;
        $this->canUseFamily($request, $familyId);
        $today = $this->userToday($input['today'] ?? null);

        $pantry = $this->pantryFor($request, $familyId);
        $ownProfile = $familyId === null ? Profile::where('user_id', $request->user()->id)->first() : null;
        $blockedIngredients = $familyId === null
            ? $this->profileBlockedIngredients($ownProfile)
            : $this->familyBlockedIngredients($familyId);
        $expiring =$this->insights->expiringItems($pantry, $today);
        $expiringNames = array_map(fn (array $item) => strtolower($item['name']), $expiring);
        // Cook now refuses a rice/noodle dish for a diabetic or low-sugar profile, so Home must not suggest one.
        // (Family scope picks its diners later, so only a personal diabetic profile narrows the suggestions.)
        $lowSugar = $this->lowSugar()->isLowSugarProfile($ownProfile);
        // The date is in the key because "expires in N days" changes at midnight.
        $signature = $this->recommendationCacheSignature($request, $familyId, $pantry).':'.$today->toDateString().($lowSugar ? ':low-sugar' : '');
        $taste = new TastePreferences($this->tasteProfiles($request, $familyId), $familyId === null);
        $results = Cache::remember('recipe_recommendations:v4:'.$signature, now()->addSeconds(30), function () use ($matcher, $pantry, $blockedIngredients, $expiringNames, $lowSugar, $taste) {
            return \App\Services\RecipeCatalog::all()
                ->filter(fn (Recipe $recipe) => ! $this->foodSafety->recipeConflicts($recipe, $blockedIngredients))
                ->filter(fn (Recipe $recipe) => $this->lowSugar()->allows($recipe, $lowSugar))
                ->map(fn (Recipe $recipe) => $this->cacheableMatch($recipe, $pantry, $matcher, $expiringNames, $taste))
                ->sortByDesc('rank_score')
                ->values()
                ->all();
        });

        return response()->json(['recommendations' => $results, 'expiring_items' => $expiring]);
    }

    /** The caller's calendar day; a client date more than a day away from server time is ignored. */
    private function userToday(?string $date): CarbonImmutable
    {
        $serverToday = CarbonImmutable::today();
        if ($date === null) {
            return $serverToday;
        }
        $clientToday = CarbonImmutable::createFromFormat('!Y-m-d', $date);

        return abs($serverToday->diffInDays($clientToday, false)) <= 1 ? $clientToday : $serverToday;
    }

    private function familyBlockedIngredients(int $familyId): array
    {
        return HouseholdProfile::where('family_id', $familyId)->get()
            ->flatMap(function (HouseholdProfile $profile) {
                return $this->foodSafety->blockedTerms([$profile]);
            })
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    private function profileBlockedIngredients(?Profile $profile): array
    {
        if (! $profile) {
            return [];
        }
        return $this->foodSafety->blockedTerms([$profile])->all();
    }

    /**
     * Search the menu in the caller's active scope.
     *
     * `include_match=1` is used by the mobile menu finder. It keeps the
     * normal paginator shape but turns each result into a pantry-match card.
     */
    public function index(Request $request, RecipeMatcher $matcher)
    {
        $filters = $request->validate([
            'region' => 'nullable|string|max:100',
            'q' => 'nullable|string|max:100',
            'meal_type' => 'nullable|string|max:100',
            'difficulty' => 'nullable|string|max:100',
            'max_time' => 'nullable|integer|min:1|max:1440',
            'per_page' => 'nullable|integer|min:1|max:50',
            'family_id' => 'nullable|integer|exists:families,id',
            'include_match' => 'nullable|boolean',
            // "What are you craving?" (MealInsights::TAGS) and "Healthiest first".
            // "almost" = missing only 1-2 ingredients from the pantry (one small shopping trip away).
            'craving' => 'nullable|in:'.implode(',', [...MealInsights::TAGS, 'almost']),
            'sort' => 'nullable|in:name,healthiest,for_you',
            'today' => 'nullable|date_format:Y-m-d',
        ]);
        $search = trim($filters['q'] ?? '');
        $familyId = $filters['family_id'] ?? null;
        $this->canUseFamily($request, $familyId);
        $blockedIngredients = $familyId === null
            ? $this->profileBlockedIngredients(Profile::where('user_id', $request->user()->id)->first())
            : $this->familyBlockedIngredients($familyId);

        $recipes = Recipe::with('ingredients')
            ->when($filters['region'] ?? null, fn ($q, $region) => $q->where('region', $region))
            ->when($filters['meal_type'] ?? null, fn ($q, $mealType) => $q->where('meal_type', $mealType))
            ->when($filters['difficulty'] ?? null, fn ($q, $difficulty) => $q->where('difficulty', $difficulty))
            ->when($filters['max_time'] ?? null, fn ($q, $maxTime) => $q->whereRaw('COALESCE(prep_time, 0) + COALESCE(cook_time, 0) <= ?', [$maxTime]))
            ->when($search !== '', fn ($q) => $q->where(function ($recipes) use ($search) {
                $recipes->where('name', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%")
                    ->orWhere('meal_type', 'like', "%{$search}%")
                    ->orWhere('region', 'like', "%{$search}%")
                    ->orWhereHas('ingredients', fn ($ingredients) => $ingredients->where('name', 'like', "%{$search}%"));
            }));

        // Safety must use the same word-aware taxonomy as recommendations and
        // plans (for example, vegan excludes "egg" but not "eggplant").
        $perPage = $filters['per_page'] ?? 20;
        $page = LengthAwarePaginator::resolveCurrentPage();
        $safeRecipes = $recipes->orderBy('name')->get()
            ->filter(fn (Recipe $recipe) => ! $this->foodSafety->recipeConflicts($recipe, $blockedIngredients))
            ->values();
        // Cravings and health sorting run before pagination so every page is consistent.
        $craving = $filters['craving'] ?? null;
        $expiringNames = $craving === 'use_it_up' || ($filters['include_match'] ?? false)
            ? array_map(fn (array $item) => strtolower($item['name']), $this->insights->expiringItems($this->pantryForSearch($request, $familyId), $this->userToday($filters['today'] ?? null)))
            : [];
        if ($craving === 'almost') {
            $searchPantry = $this->pantryForSearch($request, $familyId);
            $safeRecipes = $safeRecipes
                ->filter(function (Recipe $recipe) use ($matcher, $searchPantry) {
                    $missing = $matcher->match($recipe, $searchPantry)['missing_ingredients']->count();

                    return $missing >= 1 && $missing <= 2;
                })
                ->values();
        } elseif ($craving) {
            $safeRecipes = $safeRecipes
                ->filter(fn (Recipe $recipe) => in_array($craving, $this->insights->tags($recipe, $expiringNames)['tags'], true))
                ->values();
        }
        $taste = new TastePreferences($this->tasteProfiles($request, $familyId), $familyId === null);
        if (($filters['sort'] ?? 'name') === 'for_you' && ! $taste->isEmpty()) {
            // Liked foods first, disliked last; ties stay alphabetical.
            $adjust = $safeRecipes->mapWithKeys(fn (Recipe $recipe) => [$recipe->id => $taste->adjustment($taste->match($recipe))]);
            $safeRecipes = $safeRecipes
                ->sortBy([fn (Recipe $a, Recipe $b) => $adjust[$b->id] <=> $adjust[$a->id], fn (Recipe $a, Recipe $b) => strcmp($a->name, $b->name)])
                ->values();
        }
        if (($filters['sort'] ?? 'name') === 'healthiest') {
            // Score once per recipe, not once per comparison.
            $scores = $safeRecipes->mapWithKeys(fn (Recipe $recipe) => [$recipe->id => $this->insights->healthScore($recipe)]);
            $safeRecipes = $safeRecipes
                ->sortBy([fn (Recipe $a, Recipe $b) => $scores[$b->id] <=> $scores[$a->id], fn (Recipe $a, Recipe $b) => strcmp($a->name, $b->name)])
                ->values();
        }
        $results = new LengthAwarePaginator($safeRecipes->forPage($page, $perPage)->values(), $safeRecipes->count(), $perPage, $page, [
            'path' => LengthAwarePaginator::resolveCurrentPath(),
            'query' => $request->query(),
        ]);

        if (! ($filters['include_match'] ?? false)) {
            return response()->json($results);
        }

        // Discovery intentionally keeps inventories separate: family mode
        // evaluates only shared household stock, while personal mode evaluates
        // only the signed-in user's personal stock.
        $pantry = $this->pantryForSearch($request, $familyId);
        $signature = $this->recipeSearchCacheSignature($request, $familyId, $pantry, $filters, $page);
        $cards = Cache::remember('recipe_search:v4:'.$signature, now()->addSeconds(30), function () use ($results, $matcher, $pantry, $expiringNames, $taste) {
            return $results->getCollection()
                ->map(fn (Recipe $recipe) => $this->cacheableMatch($recipe, $pantry, $matcher, $expiringNames, $taste))
                ->values()
                ->all();
        });
        $results->setCollection(collect($cards));

        return response()->json($results);
    }

    /** The profiles whose likes and dislikes apply: your own, or the whole household's. */
    private function tasteProfiles(Request $request, ?int $familyId): Collection
    {
        // Loaded once per request: the cache keys and the ranking both read the same rows.
        return $this->profileRows[$request->user()->id.':'.$familyId] ??= $familyId === null
            ? Profile::where('user_id', $request->user()->id)->get()
            : $this->visibleHouseholdTaste($request, $familyId);
    }

    /**
     * Household likes/dislikes follow the same privacy rule as the profile screen: the owner and the profile's own
     * member see everything; everyone else only the lists the member chose to share (visible_to_family).
     * Ranking and card notes use only what the viewer may see, so a card can never reveal a hidden dislike.
     */
    private function visibleHouseholdTaste(Request $request, int $familyId): Collection
    {
        $viewerId = (int) $request->user()->id;
        $isOwner = (int) Family::whereKey($familyId)->value('owner_id') === $viewerId;

        return HouseholdProfile::where('family_id', $familyId)->get()->each(function (HouseholdProfile $profile) use ($viewerId, $isOwner) {
            if ($isOwner || ($profile->user_id !== null && (int) $profile->user_id === $viewerId)) {
                return;
            }
            $shared = $profile->visible_to_family ?? [];
            foreach (['likes', 'dislikes'] as $field) {
                if (($shared[$field] ?? false) !== true) {
                    $profile->setAttribute($field, []);
                }
            }
        });
    }

    /** @var array<string,Collection> */
    private array $profileRows = [];

    private function cacheableMatch(Recipe $recipe, Collection $pantry, RecipeMatcher $matcher, array $expiringNames = [], ?TastePreferences $taste = null): array
    {
        $match = $matcher->match($recipe, $pantry);
        // A card needs the summary only. The method steps, tips and the ingredient list (already sent once below as
        // available / needs-review / missing) are loaded when the recipe is opened; sending them for every card made
        // each card about 6 KB, so the Home list grew with the whole catalogue.
        $match['recipe'] = Arr::except($match['recipe']->toArray(), ['instructions', 'cooking_tips', 'ingredients', 'created_at', 'updated_at', 'created_by']);

        foreach (['available_ingredients', 'needs_review_ingredients', 'missing_ingredients'] as $key) {
            $match[$key] = $match[$key]->values()->all();
        }
        unset($match['ingredients']);

        $match['health'] = $this->insights->health($recipe);
        $tags = $this->insights->tags($recipe, $expiringNames);
        $match['tags'] = $tags['tags'];
        $match['uses_expiring'] = $tags['uses_expiring'];
        $liked = $taste ? $taste->match($recipe) : ['liked' => [], 'disliked' => []];
        $match['preference'] = $taste ? $taste->forCard($liked) : ['liked' => [], 'disliked' => [], 'liked_count' => 0, 'disliked_count' => 0];
        $match['rank_score'] = $match['match_percentage'] + ($taste ? $taste->adjustment($liked) : 0);

        return $match;
    }

    private function recommendationCacheSignature(Request $request, ?int $familyId, $pantry): string
    {
        $pantrySignature = $pantry->map(fn ($item) => implode(':', [$item->id, $item->name, $item->quantity_value, $item->unit, $item->freshness_status]))->sort()->implode('|');
        $profiles = $this->tasteProfiles($request, $familyId);
        $profileSignature = $profiles->map(fn ($profile) => implode(':', [$profile->id, json_encode($profile->allergies), json_encode($profile->dietary_restrictions), json_encode($profile->likes), json_encode($profile->dislikes), $profile->updated_at]))->sort()->implode('|');
        $recipeSignature = Recipe::max('updated_at').'|'.Recipe::count().'|'.PantryItem::max('updated_at');

        return sha1($request->user()->id.'|'.$familyId.'|'.$pantrySignature.'|'.$profileSignature.'|'.$recipeSignature);
    }

    private function recipeSearchCacheSignature(Request $request, ?int $familyId, $pantry, array $filters, int $page): string
    {
        $profiles = $this->tasteProfiles($request, $familyId);
        $profileSignature = $profiles->map(fn ($profile) => implode(':', [$profile->id, json_encode($profile->allergies), json_encode($profile->dietary_restrictions), json_encode($profile->likes), json_encode($profile->dislikes), $profile->updated_at]))->sort()->implode('|');
        return sha1(json_encode([$request->user()->id, $familyId, $filters, $page, $this->pantrySignature($pantry), $profileSignature, Recipe::max('updated_at'), Recipe::count(), PantryItem::max('updated_at')]));
    }

    private function pantrySignature($pantry): string
    {
        return $pantry->map(fn ($item) => implode(':', [$item->id, $item->name, $item->quantity_value, $item->unit, $item->freshness_status, $item->updated_at]))->sort()->implode('|');
    }

    private function pantryForSearch(Request $request, ?int $familyId)
    {
        return PantryItem::whereIn('freshness_status', ['fresh', 'review'])
            ->when(
                $familyId === null,
                fn ($items) => $items->where('user_id', $request->user()->id)->whereNull('family_id'),
                fn ($items) => $items->where('family_id', $familyId),
            )
            ->get();
    }

    public function show(Recipe $recipe)
    {
        $recipe->load('ingredients');

        return response()->json([...$recipe->toArray(), 'health' => $this->insights->health($recipe), 'tags' => $this->insights->tags($recipe)['tags']]);
    }

    public function nutrition(Recipe $recipe, RecipeNutritionService $nutrition)
    {
        return response()->json($nutrition->calculate($recipe));
    }

    public function linkIngredientNutrition(Request $request, Recipe $recipe, int $ingredientId, UsdaFoodDataService $usda, RecipeNutritionService $nutrition)
    {
        abort_unless($recipe->created_by === $request->user()->id, 403);
        $ingredient = $recipe->ingredients()->findOrFail($ingredientId);
        $data = $request->validate([
            'nutrition_food_id' => 'nullable|integer|exists:nutrition_foods,id|required_without:fdc_id',
            'fdc_id' => 'nullable|integer|min:1|required_without:nutrition_food_id',
            'nutrition_grams' => 'required|numeric|gt:0|max:100000',
        ]);
        $foodId = $data['nutrition_food_id'] ?? $usda->cacheFood($data['fdc_id'])->id;
        $ingredient->update(['nutrition_food_id' => $foodId, 'nutrition_grams' => $data['nutrition_grams']]);

        return response()->json($nutrition->updateRecipeMacros($recipe->fresh()));
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $recipe = Recipe::create($data + ['created_by' => $request->user()->id]);
        $recipe->ingredients()->createMany($data['ingredients'] ?? []);

        return response()->json($recipe->load('ingredients'), 201);
    }

    public function update(Request $request, Recipe $recipe)
    {
        abort_unless($recipe->created_by === $request->user()->id, 403);
        $data = $this->validated($request, true);
        $recipe->update(collect($data)->except('ingredients')->all());
        if (array_key_exists('ingredients', $data)) {
            $recipe->ingredients()->delete();
            $recipe->ingredients()->createMany($data['ingredients']);
        }

        return response()->json($recipe->load('ingredients'));
    }

    public function uploadImage(Request $request, Recipe $recipe)
    {
        abort_unless($recipe->created_by === $request->user()->id, 403);

        $data = $request->validate([
            'image' => ['required', 'file', 'image', 'mimes:jpeg,jpg,png,webp', 'max:5120'],
        ]);

        $oldImage = $recipe->image;
        $recipe->update(['image' => $data['image']->store('recipes', 'public')]);
        $this->deleteStoredImage($oldImage);

        return response()->json($recipe->fresh()->load('ingredients'));
    }

    public function destroy(Request $request, Recipe $recipe)
    {
        abort_unless($recipe->created_by === $request->user()->id, 403);
        $recipe->delete();

        return response()->noContent();
    }

    private function validated(Request $request, bool $partial = false): array
    {
        $prefix = $partial ? 'sometimes|' : 'required|';

        return $request->validate([
            'name' => $prefix.'string|max:255', 'description' => 'nullable|string', 'instructions' => ($partial ? 'sometimes|' : 'required|').'string', 'cooking_tips' => 'nullable|string', 'region' => 'nullable|string|max:255',
            'prep_time' => 'nullable|integer|min:0', 'cook_time' => 'nullable|integer|min:0', 'servings' => 'nullable|integer|min:1',
            'meal_type' => 'nullable|string|max:255', 'difficulty' => 'nullable|string|max:255',
            'calories' => 'nullable|numeric|min:0', 'protein' => 'nullable|numeric|min:0', 'carbs' => 'nullable|numeric|min:0', 'fat' => 'nullable|numeric|min:0',
            'ingredients' => ($partial ? 'sometimes|' : 'required|').'array|min:1', 'ingredients.*.name' => 'required_with:ingredients|string|max:255',
            'ingredients.*.quantity' => 'nullable|string|max:255', 'ingredients.*.unit' => 'nullable|string|max:255', 'ingredients.*.nutrition_food_id' => 'nullable|integer|exists:nutrition_foods,id', 'ingredients.*.nutrition_grams' => 'nullable|numeric|gt:0|max:100000', 'ingredients.*.is_substitute' => 'nullable|boolean',
        ]);
    }

    private function deleteStoredImage(?string $image): void
    {
        if ($image && str_starts_with($image, 'recipes/')) {
            Storage::disk('public')->delete($image);
        }
    }
}
