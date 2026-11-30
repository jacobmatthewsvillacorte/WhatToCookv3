<?php

namespace App\Http\Controllers;

use App\Models\Ingredient;
use App\Models\MealPlan;
use App\Models\NutritionFood;
use App\Models\Recipe;
use App\Services\IngredientCatalogService;
use App\Services\RecipeCompleteness;
use App\Services\RecipeNutritionService;
use App\Services\UsdaFoodDataService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AdminRecipeController extends Controller
{
    private const FILTERS = [
        'all' => 'All',
        'attention' => 'Needs attention',
        'photo' => 'No photo',
        'nutrition' => 'Nutrition not connected',
        'description' => 'No description',
        'ready' => 'Ready',
    ];

    public function index(Request $request, RecipeCompleteness $completeness): View
    {
        $search = trim((string) $request->query('q', ''));
        $filter = array_key_exists((string) $request->query('filter'), self::FILTERS) ? (string) $request->query('filter') : 'all';

        // The recipe catalogue is small (hundreds, not millions), so assess every match once,
        // count each problem for the summary tiles, then filter and paginate in memory.
        $assessed = Recipe::query()
            ->with('ingredients.nutritionFood')
            ->withCount('ingredients')
            ->when($search !== '', fn ($query) => $query->where(function ($recipes) use ($search) {
                $recipes->where('name', 'like', "%{$search}%")
                    ->orWhere('region', 'like', "%{$search}%")
                    ->orWhere('meal_type', 'like', "%{$search}%");
            }))
            ->orderBy('name')
            ->get()
            ->map(function (Recipe $recipe) use ($completeness) {
                $recipe->setRelation('completeness', null);
                $recipe->setAttribute('completeness_report', $completeness->assess($recipe));

                return $recipe;
            });

        $counts = [
            'all' => $assessed->count(),
            'ready' => $assessed->filter(fn ($r) => $r->completeness_report['ready'])->count(),
            'attention' => $assessed->filter(fn ($r) => ! $r->completeness_report['ready'])->count(),
            'photo' => $assessed->filter(fn ($r) => in_array('photo', $r->completeness_report['missing'], true))->count(),
            'nutrition' => $assessed->filter(fn ($r) => in_array('nutrition', $r->completeness_report['missing'], true))->count(),
            'description' => $assessed->filter(fn ($r) => in_array('description', $r->completeness_report['missing'], true))->count(),
        ];

        $visible = match ($filter) {
            'attention' => $assessed->reject(fn ($r) => $r->completeness_report['ready']),
            'ready' => $assessed->filter(fn ($r) => $r->completeness_report['ready']),
            'photo', 'nutrition', 'description' => $assessed->filter(fn ($r) => in_array($filter, $r->completeness_report['missing'], true)),
            default => $assessed,
        };

        $page = max(1, (int) $request->query('page', 1));
        $recipes = new LengthAwarePaginator(
            $visible->forPage($page, 15)->values(),
            $visible->count(),
            15,
            $page,
            ['path' => $request->url(), 'query' => $request->query()],
        );

        return view('admin.recipes.index', [
            'recipes' => $recipes,
            'search' => $search,
            'filter' => $filter,
            'filters' => self::FILTERS,
            'counts' => $counts,
            'usdaConfigured' => filled(config('services.usda.key')),
        ]);
    }

    public function mealPlansIndex(Request $request): View
    {
        $search = trim((string) $request->query('q', ''));

        $mealPlans = MealPlan::query()
            ->with(['recipe', 'family', 'user'])
            ->when($search !== '', fn ($query) => $query->where(function ($mealPlans) use ($search) {
                $mealPlans->where('meal_type', 'like', "%{$search}%")
                    ->orWhere('status', 'like', "%{$search}%")
                    ->orWhere('planned_date', 'like', "%{$search}%")
                    ->orWhereHas('recipe', fn ($query) => $query->where('name', 'like', "%{$search}%"));
            }))
            ->orderByDesc('planned_date')
            ->paginate(15)
            ->withQueryString();

        return view('admin.meal-plans.index', compact('mealPlans', 'search'));
    }

    public function create(): View
    {
        return view('admin.recipes.create', [
            'recipe' => new Recipe,
            'ingredients' => [['name' => '', 'quantity' => '', 'unit' => '', 'is_substitute' => false]],
        ]);
    }

    public function store(Request $request, UsdaFoodDataService $usda, RecipeNutritionService $nutrition): RedirectResponse
    {
        $data = $this->validated($request);

        try {
            $recipe = DB::transaction(function () use ($data, $request, $usda) {
                $recipe = Recipe::create(collect($data)->except('ingredients')->all() + [
                    'created_by' => $request->user()->id,
                ]);
                $recipe->ingredients()->createMany($this->nutritionLinkedIngredients($data['ingredients'], $usda));

                return $recipe;
            });
        } catch (\Throwable $e) {
            if ($request->hasFile('image_file')) {
                $this->deleteStoredImage($data['image'] ?? null); // the upload was stored before the save failed
            }
            throw $e;
        }
        $this->refreshMacros($recipe, $nutrition);

        return redirect()->route('admin.recipes.edit', $recipe)
            ->with('success', 'Recipe created. You can continue editing it below.');
    }

    public function edit(Recipe $recipe, RecipeCompleteness $completeness): View
    {
        // Nutrition is previewed in the form and calculated server-side on save (updateRecipeMacros).
        $recipe->load('ingredients.nutritionFood');

        return view('admin.recipes.edit', [
            'recipe' => $recipe,
            'report' => $completeness->assess($recipe),
            'ingredients' => $recipe->ingredients
                ->map(fn ($ingredient) => array_merge(
                    $ingredient->only(['name', 'quantity', 'unit', 'nutrition_grams', 'is_substitute']),
                    [
                        'nutrition_fdc_id' => $ingredient->nutritionFood?->fdc_id,
                        'nutrition_food_id' => $ingredient->nutrition_food_id, // kept so a local (non-USDA) food link survives a save
                        'nutrition_description' => $ingredient->nutritionFood?->description,
                        'nutrition_per_100g' => $ingredient->nutritionFood?->nutrients,
                    ]
                ))
                ->all(),
        ]);
    }

    public function update(Request $request, Recipe $recipe, UsdaFoodDataService $usda, RecipeNutritionService $nutrition): RedirectResponse
    {
        $data = $this->validated($request, $recipe);
        $oldImage = $recipe->image;

        try {
            DB::transaction(function () use ($data, $recipe, $usda) {
                $recipe->update(collect($data)->except('ingredients')->all());
                $recipe->ingredients()->delete();
                $recipe->ingredients()->createMany($this->nutritionLinkedIngredients($data['ingredients'], $usda));
            });
        } catch (\Throwable $e) {
            if ($request->hasFile('image_file') && ($data['image'] ?? null) !== $oldImage) {
                $this->deleteStoredImage($data['image'] ?? null);
            }
            throw $e;
        }
        if ($oldImage !== $recipe->image) {
            $this->deleteStoredImage($oldImage);
        }
        $this->refreshMacros($recipe->fresh(), $nutrition);

        return redirect()->route('admin.recipes.edit', $recipe)
            ->with('success', 'Recipe updated.');
    }

    public function destroy(Recipe $recipe): RedirectResponse
    {
        $image = $recipe->image;
        $recipe->delete();
        $this->deleteStoredImage($image);

        return redirect()->route('admin.recipes.index')->with('success', 'Recipe deleted.');
    }

    /** Search FoodData Central without exposing the USDA key to the browser. */
    public function nutritionSearch(Request $request, UsdaFoodDataService $usda): JsonResponse
    {
        $data = $request->validate(['query' => ['required', 'string', 'min:2', 'max:255'], 'brands' => ['nullable', 'boolean']]);

        if (! filled(config('services.usda.key'))) {
            return response()->json([
                'message' => 'USDA nutrition service is not configured. Add USDA_API_KEY to the backend .env file.',
            ], 503);
        }

        return response()->json(['foods' => $usda->searchFoods($data['query'], (bool) ($data['brands'] ?? false))]);
    }

    /**
     * Proposes a USDA food for each ingredient name. Proposals only: nothing is saved or connected here.
     * Prefers the food an admin already chose for the same ingredient in other recipes, then a generic USDA match.
     */
    public function nutritionSuggest(Request $request, UsdaFoodDataService $usda, IngredientCatalogService $catalog, RecipeNutritionService $nutrition): JsonResponse
    {
        $request->validate([
            'names' => ['required', 'array', 'min:1', 'max:15'],
            'names.*' => ['nullable', 'string', 'max:255'],
            'current' => ['nullable', 'array'],
            'current.*' => ['nullable', 'integer'],
        ]);
        $names = $request->input('names', []);
        $current = (array) $request->input('current', []);

        $suggestions = [];
        foreach (array_unique($names) as $name) {
            if (mb_strlen(trim((string) $name)) < 2) {
                continue; // too short to match anything meaningful
            }
            $canonical = $catalog->approvedCanonicalName($name) ?? $name;
            $currentFdc = (int) ($current[$name] ?? 0); // the food already connected to this row, if any
            $connected = $currentFdc > 0;
            if ($connected) {
                $currentFood = NutritionFood::where('fdc_id', $currentFdc)->first();
                if ($currentFood && $nutrition->coversAllNutrients($currentFood->nutrients, $currentFood->source)) {
                    continue; // already on a record with every nutrient: nothing to improve
                }
            }

            // 1. Foods an admin already chose for the same ingredient in other recipes, most used first.
            $used = Ingredient::query()
                ->whereNotNull('nutrition_food_id')
                ->whereHas('nutritionFood', fn ($query) => $query->whereNotNull('fdc_id'))
                ->whereRaw('lower(name) = ?', [mb_strtolower($canonical)])
                ->selectRaw('nutrition_food_id, count(*) as uses')
                ->groupBy('nutrition_food_id')
                ->orderByDesc('uses')
                ->limit(5)
                ->get()
                ->map(fn ($row) => ['food' => NutritionFood::find($row->nutrition_food_id), 'uses' => (int) $row->uses])
                ->filter(fn ($row) => $row['food'] && (int) $row['food']->fdc_id !== $currentFdc);

            $pick = $used->first(fn ($row) => $nutrition->coversAllNutrients($row['food']->nutrients, $row['food']->source))
                ?? ($connected ? null : $used->first()); // for an unconnected row an imperfect known food still beats nothing
            if ($pick) {
                $food = $pick['food'];
                $suggestions[$name] = [
                    'source' => 'other_recipes',
                    'uses' => $pick['uses'],
                    'fdc_id' => $food->fdc_id,
                    'description' => $food->description,
                    'nutrients_per_100g' => $food->nutrients,
                    'complete' => $nutrition->coversAllNutrients($food->nutrients, $food->source),
                    'replaces' => $connected,
                ];

                continue;
            }

            // 2. USDA: generic foods only; take the first result that has every nutrient.
            if (! filled(config('services.usda.key'))) {
                continue;
            }
            try {
                $searchPhrase = config('usda_search_hints.'.mb_strtolower($canonical).'.search') ?: $canonical;
                $results = collect($usda->suggest($searchPhrase, 8))
                    ->filter(fn ($food) => $food['fdc_id'] && $food['description'] && (int) $food['fdc_id'] !== $currentFdc);
            } catch (\Throwable) {
                continue; // USDA down or rate limited: this ingredient just gets no suggestion.
            }
            $best = $results->first(fn ($food) => $nutrition->coversAllNutrients($food['nutrients_per_100g'] ?? null))
                ?? ($connected ? null : $results->first());
            if ($best) {
                $suggestions[$name] = ['source' => 'usda', 'complete' => $nutrition->coversAllNutrients($best['nutrients_per_100g'] ?? null), 'replaces' => $connected] + $best;
            }
        }

        return response()->json(['suggestions' => $suggestions]);
    }

    private function validated(Request $request, ?Recipe $recipe = null): array
    {
        // Explain PHP upload failures in plain words instead of a generic "failed to upload".
        $uploadedImage = $request->file('image_file');
        if ($uploadedImage && $uploadedImage->getError() !== UPLOAD_ERR_OK) {
            $message = match ($uploadedImage->getError()) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The image is too large. Choose an image no larger than 5 MB.',
                UPLOAD_ERR_PARTIAL => 'The image upload was interrupted. Please try again.',
                UPLOAD_ERR_NO_TMP_DIR => 'The server is missing its temporary upload folder.',
                UPLOAD_ERR_CANT_WRITE => 'The server could not save the uploaded image.',
                default => 'The image could not be uploaded. Please choose another file.',
            };

            throw ValidationException::withMessages(['image_file' => [$message]]);
        }

        $ingredients = collect($request->input('ingredients', []))
            ->filter(fn ($ingredient) => filled($ingredient['name'] ?? null))
            ->values()
            ->all();
        $request->merge(['ingredients' => $ingredients]);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'instructions' => ['required', 'string'],
            'cooking_tips' => ['nullable', 'string'],
            'region' => ['nullable', 'string', 'max:255'],
            'prep_time' => ['nullable', 'integer', 'min:0'],
            'cook_time' => ['nullable', 'integer', 'min:0'],
            'servings' => ['nullable', 'integer', 'min:1'],
            'meal_type' => ['nullable', 'string', 'max:255'],
            'difficulty' => ['nullable', 'string', 'max:255'],
            'image_file' => ['nullable', 'file', 'image', 'mimes:jpeg,jpg,png,webp', 'max:5120'],
            'calories' => ['nullable', 'numeric', 'min:0'],
            'protein' => ['nullable', 'numeric', 'min:0'],
            'carbs' => ['nullable', 'numeric', 'min:0'],
            'fat' => ['nullable', 'numeric', 'min:0'],
            'ingredients' => ['required', 'array', 'min:1'],
            'ingredients.*.name' => ['required', 'string', 'max:255'],
            'ingredients.*.quantity' => ['nullable', 'string', 'max:255'],
            'ingredients.*.unit' => ['nullable', 'string', 'max:255'],
            'ingredients.*.nutrition_fdc_id' => ['nullable', 'integer', 'min:1'],
            'ingredients.*.nutrition_food_id' => ['nullable', 'integer', 'exists:nutrition_foods,id'],
            'ingredients.*.nutrition_grams' => ['nullable', 'numeric', 'gt:0', 'max:100000'],
            'ingredients.*.is_substitute' => ['nullable', 'boolean'],
        ]);

        // A connected USDA food needs a weight: typed grams, or a plain weight quantity ("2 kg") we can convert.
        $nutritionService = app(RecipeNutritionService::class);
        foreach ($data['ingredients'] as $index => $ingredient) {
            $isLinked = filled($ingredient['nutrition_fdc_id'] ?? null) || filled($ingredient['nutrition_food_id'] ?? null);
            if (! $isLinked && filled($ingredient['nutrition_grams'] ?? null)) {
                throw ValidationException::withMessages(["ingredients.$index.nutrition_fdc_id" => ['Choose a USDA food for this weight, or clear the weight.']]);
            }
            $hasWeight = filled($ingredient['nutrition_grams'] ?? null)
                || $nutritionService->gramsFromQuantity($ingredient['quantity'] ?? null, $ingredient['unit'] ?? null) !== null;
            if ($isLinked && ! $hasWeight) {
                throw ValidationException::withMessages(["ingredients.$index.nutrition_grams" => ['Enter the ingredient weight in grams, or give the quantity in g, kg, oz or lb.']]);
            }
        }

        $existing = Recipe::query()
            ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($data['name']))])
            ->when($recipe, fn ($query) => $query->whereKeyNot($recipe->id))
            ->exists();
        if ($existing) {
            throw ValidationException::withMessages(['name' => ['A recipe with this name already exists.']]);
        }

        $catalog = app(IngredientCatalogService::class);
        $seen = [];
        foreach ($data['ingredients'] as $index => &$ingredient) {
            $canonicalName = $catalog->approvedCanonicalName($ingredient['name']);
            if ($canonicalName === null) {
                throw ValidationException::withMessages(["ingredients.$index.name" => ['Choose an ingredient from the approved pantry catalogue.']]);
            }
            $key = mb_strtolower($canonicalName);
            if (isset($seen[$key])) {
                throw ValidationException::withMessages(["ingredients.$index.name" => ["Duplicate ingredient; it is already listed as {$canonicalName}."]]);
            }
            $seen[$key] = true;
            $ingredient['name'] = $canonicalName;
        }
        unset($ingredient);

        if ($request->hasFile('image_file')) {
            $data['image'] = $request->file('image_file')->store('recipes', 'public');
        } elseif ($recipe && filled($recipe->image)) {
            $data['image'] = $recipe->image;
        } else {
            $data['image'] = null;
        }
        unset($data['image_file']);

        return $data;
    }

    private function deleteStoredImage(?string $image): void
    {
        if ($image && str_starts_with($image, 'recipes/')) {
            Storage::disk('public')->delete($image);
        }
    }

    /** Recalculate saved macros, but never wipe hand-entered values when no ingredient is connected to USDA yet. */
    private function refreshMacros(Recipe $recipe, RecipeNutritionService $nutrition): void
    {
        $recipe->loadMissing('ingredients');
        if ($recipe->ingredients->reject(fn ($item) => $item->is_substitute)->whereNotNull('nutrition_food_id')->isEmpty()) {
            return;
        }

        $nutrition->updateRecipeMacros($recipe);
    }

    /** Reuse a cached USDA record that has nutrient coverage info; otherwise fetch (and upgrade) it. */
    private function cachedFoodOrFetch(int $fdcId, UsdaFoodDataService $usda): NutritionFood
    {
        $cached = NutritionFood::where('fdc_id', $fdcId)->first();
        if ($cached && is_array($cached->nutrients) && array_key_exists('available_nutrients', $cached->nutrients)) {
            return $cached;
        }

        return $usda->cacheFood($fdcId);
    }

    private function nutritionLinkedIngredients(array $ingredients, UsdaFoodDataService $usda): array
    {
        return collect($ingredients)->map(function (array $ingredient) use ($usda) {
            $fdcId = $ingredient['nutrition_fdc_id'] ?? null;
            unset($ingredient['nutrition_fdc_id']);

            if ($fdcId !== null) {
                // Reuse an already-cached USDA record so saving never needs the live API for a food we already have.
                $ingredient['nutrition_food_id'] = $this->cachedFoodOrFetch((int) $fdcId, $usda)->id;
            }

            return $ingredient;
        })->all();
    }
}
