@php
    $formIngredients = old('ingredients', $ingredients);
    // After a failed save the submitted rows only carry an FDC id; restore the cached USDA record so the row looks and previews as before.
    $formIngredients = collect($formIngredients)->map(function ($row) {
        if ((filled($row['nutrition_fdc_id'] ?? null) || filled($row['nutrition_food_id'] ?? null)) && ! array_key_exists('nutrition_per_100g', $row)) {
            $food = filled($row['nutrition_fdc_id'] ?? null)
                ? \App\Models\NutritionFood::where('fdc_id', (int) $row['nutrition_fdc_id'])->first()
                : \App\Models\NutritionFood::find((int) $row['nutrition_food_id']);
            $row['nutrition_description'] = $food?->description;
            $row['nutrition_per_100g'] = $food?->nutrients;
        }

        return $row;
    })->all();
    if (count($formIngredients) === 0) {
        $formIngredients = [['name' => '', 'quantity' => '', 'nutrition_fdc_id' => '', 'nutrition_grams' => '', 'unit' => '', 'is_substitute' => false]];
    }
@endphp

<form class="stack" method="POST" action="{{ $action }}" enctype="multipart/form-data">
    @csrf
    @if ($method !== 'POST')
        @method($method)
    @endif

    <section class="card">
    <h2>Recipe details</h2>
    <div class="field-grid">
        <div class="field">
            <label for="name">Recipe name *</label>
            <input id="name" name="name" value="{{ old('name', $recipe->name) }}" required>
            @error('name') <p class="error-text">{{ $message }}</p> @enderror
        </div>
        <div class="field">
            <label for="region">Region / cuisine</label>
            <input id="region" name="region" value="{{ old('region', $recipe->region) }}" placeholder="e.g. Filipino">
            @error('region') <p class="error-text">{{ $message }}</p> @enderror
        </div>
        <div class="field">
            <label for="meal_type">Meal type</label>
            <select id="meal_type" name="meal_type">
                <option value="">Select a type</option>
                @foreach (['breakfast' => 'Breakfast', 'lunch' => 'Lunch', 'dinner' => 'Dinner', 'snack' => 'Snack'] as $value => $label)
                    <option value="{{ $value }}" @selected(old('meal_type', $recipe->meal_type) === $value)>{{ $label }}</option>
                @endforeach
            </select>
            @error('meal_type') <p class="error-text">{{ $message }}</p> @enderror
        </div>
        <div class="field">
            <label for="difficulty">Difficulty</label>
            <select id="difficulty" name="difficulty">
                @foreach (['easy' => 'Easy', 'medium' => 'Medium', 'hard' => 'Hard'] as $value => $label)
                    <option value="{{ $value }}" @selected(old('difficulty', $recipe->difficulty ?: 'easy') === $value)>{{ $label }}</option>
                @endforeach
            </select>
            @error('difficulty') <p class="error-text">{{ $message }}</p> @enderror
        </div>
        <div class="field">
            <label for="prep_time">Prep time (minutes)</label>
            <input id="prep_time" name="prep_time" type="number" min="0" value="{{ old('prep_time', $recipe->prep_time) }}">
            @error('prep_time') <p class="error-text">{{ $message }}</p> @enderror
        </div>
        <div class="field">
            <label for="cook_time">Cook time (minutes)</label>
            <input id="cook_time" name="cook_time" type="number" min="0" value="{{ old('cook_time', $recipe->cook_time) }}">
            @error('cook_time') <p class="error-text">{{ $message }}</p> @enderror
        </div>
        <div class="field">
            <label for="servings">Servings</label>
            <input id="servings" name="servings" type="number" min="1" value="{{ old('servings', $recipe->servings ?: 2) }}">
            @error('servings') <p class="error-text">{{ $message }}</p> @enderror
        </div>
        <div class="field">
            <label for="image_file">Upload recipe image</label>
            <input id="image_file" name="image_file" type="file" accept="image/jpeg,image/png,image/webp">
            <p class="help">JPEG, PNG, or WebP; maximum 5 MB. Uploaded files are stored outside source control.</p>
            @error('image_file') <p class="error-text">{{ $message }}</p> @enderror
        </div>
        <div class="field full">
            <label for="description">Description</label>
            <textarea id="description" name="description" placeholder="A short description of the dish">{{ old('description', $recipe->description) }}</textarea>
            @error('description') <p class="error-text">{{ $message }}</p> @enderror
        </div>
        <div class="field full">
            <label for="instructions">Instructions *</label>
            <textarea id="instructions" name="instructions" required placeholder="1. Prepare ingredients...&#10;2. Cook...">{{ old('instructions', $recipe->instructions) }}</textarea>
            @error('instructions') <p class="error-text">{{ $message }}</p> @enderror
        </div>
        <div class="field full">
            <label for="cooking_tips">Cooking tips</label>
            <textarea id="cooking_tips" name="cooking_tips" placeholder="Optional substitutions, serving suggestions, or safety notes">{{ old('cooking_tips', $recipe->cooking_tips) }}</textarea>
            @error('cooking_tips') <p class="error-text">{{ $message }}</p> @enderror
        </div>
    </div>

    </section>

    <section class="card">
    <h2>Ingredients</h2>
    <p class="subheading">At least one approved pantry-catalogue ingredient is required. Names are standardized for pantry matching and shopping lists.</p>
    @error('ingredients') <p class="error-text">{{ $message }}</p> @enderror

    @php($catalogNames = \App\Models\IngredientCatalog::where('is_approved', true)->orderBy('canonical_name')->pluck('canonical_name'))
    <datalist id="ingredient-names">@foreach ($catalogNames as $catalogName)<option value="{{ $catalogName }}">@endforeach</datalist>

    <div class="toolbar">
        <button class="btn btn--secondary btn--small" type="button" data-suggest-usda>Suggest USDA matches</button>
        <button class="btn btn--small" type="button" data-accept-suggestions hidden>Accept all suggestions</button>
        <span class="help" data-suggest-status role="status" aria-live="polite">Finds the best USDA food for each ingredient that is not connected, or whose USDA food has gaps. You review before anything changes.</span>
    </div>

    <div id="ingredientRows">
        @foreach ($formIngredients as $index => $ingredient)
            <div class="ingredient-row" data-ingredient-row data-nutrition-per-100g='@json($ingredient["nutrition_per_100g"] ?? null)'>
                <div class="field">
                    <label>Ingredient *</label>
                    <input name="ingredients[{{ $index }}][name]" value="{{ $ingredient['name'] ?? '' }}" required list="ingredient-names" autocomplete="off" placeholder="e.g. Chicken">
                    @error("ingredients.$index.name") <p class="error-text">{{ $message }}</p> @enderror
                </div>
                <div class="field">
                    <label>Quantity</label>
                    <input name="ingredients[{{ $index }}][quantity]" value="{{ $ingredient['quantity'] ?? '' }}" placeholder="e.g. 500">
                    @error("ingredients.$index.quantity") <p class="error-text">{{ $message }}</p> @enderror
                </div>
                <div class="field">
                    <label>Unit</label>
                    <input name="ingredients[{{ $index }}][unit]" value="{{ $ingredient['unit'] ?? '' }}" placeholder="e.g. g, cup, pcs">
                    @error("ingredients.$index.unit") <p class="error-text">{{ $message }}</p> @enderror
                </div>
                <div class="field">
                    <label>USDA food record</label>
                    <input data-nutrition-query value="{{ $ingredient['name'] ?? '' }}" placeholder="Search USDA food">
                    <p class="help usda-hint" data-usda-hint hidden></p>
                    <button class="btn btn--secondary btn--small" type="button" data-search-nutrition>Search USDA</button>
                    <div data-nutrition-results class="nutrition-results" aria-live="polite">@if (!empty($ingredient['nutrition_fdc_id']))<p class="nutrition-selected">Saved USDA record: {{ ($ingredient['nutrition_description'] ?? null) ?: 'Food record' }} (FDC {{ $ingredient['nutrition_fdc_id'] }}).</p>@elseif (!empty($ingredient['nutrition_food_id']))<p class="nutrition-selected">Saved food record: {{ ($ingredient['nutrition_description'] ?? null) ?: 'Food record' }} (not from USDA).</p>@endif</div>
                </div>
                <div class="field">
                    <label>USDA FDC ID</label>
                    <input data-fdc-id name="ingredients[{{ $index }}][nutrition_fdc_id]" type="number" min="1" value="{{ $ingredient['nutrition_fdc_id'] ?? '' }}" placeholder="Select a search result">
                    <input data-food-id type="hidden" name="ingredients[{{ $index }}][nutrition_food_id]" value="{{ $ingredient['nutrition_food_id'] ?? '' }}">
                    @error("ingredients.$index.nutrition_fdc_id") <p class="error-text">{{ $message }}</p> @enderror
                </div>
                <div class="field">
                    <label>Ingredient weight (g)</label>
                    <input name="ingredients[{{ $index }}][nutrition_grams]" type="number" min="0.001" step="0.001" value="{{ $ingredient['nutrition_grams'] ?? '' }}" placeholder="e.g. 500">
                    <p class="help">Use the actual edible weight for this recipe.</p>
                    @error("ingredients.$index.nutrition_grams") <p class="error-text">{{ $message }}</p> @enderror
                </div>
                <div class="field ingredient-actions">
                    <input type="hidden" name="ingredients[{{ $index }}][is_substitute]" value="{{ (int) ($ingredient['is_substitute'] ?? false) }}">
                    @if (!($ingredient['is_substitute'] ?? false))
                        <button class="btn btn--secondary btn--small" type="button" data-toggle-alternatives>{{ (($ingredient['is_substitute'] ?? false) || (($ingredient['name'] ?? '') !== '')) ? 'Hide alternative' : 'Show alternative' }}</button>
                    @endif
                    <button class="btn btn--danger btn--small" type="button" data-remove-ingredient>Remove</button>
                </div>
                @if (!($ingredient['is_substitute'] ?? false))
                    <div class="field full" data-alternatives>
                        <label>Alternative ingredients</label>
                        <div data-alternative-list class="help" aria-live="polite"></div>
                        <div data-alternative-form class="alt-form">
                            <div><label>Ingredient</label><input data-alternative-name placeholder="e.g. Tofu"></div>
                            <div><label>Quantity</label><input data-alternative-quantity placeholder="Same"></div>
                            <div><label>Unit</label><input data-alternative-unit placeholder="Same"></div>
                            <button class="btn btn--secondary btn--small" type="button" data-add-alternative>Add ingredient</button>
                            <button class="btn btn--secondary btn--small" type="button" data-hide-alternative-form>Hide</button>
                        </div>
                    </div>
                @endif
            </div>
        @endforeach
    </div>
    <div class="actions end">
        <button class="btn btn--secondary btn--small" type="button" id="addIngredient">+ Add another ingredient</button>
    </div>

    </section>

    <section class="card">
    <h2>Automatic nutrition preview</h2>
    <p class="subheading nutrition-preview-copy">Values are calculated from the selected USDA food records and ingredient weights. Save the recipe to calculate and store the final nutrition.</p>
    <div class="nutrition-preview" data-nutrition-preview>
        <div><span>Calories</span><strong data-preview-value="calories">0</strong><small> kcal per serving</small></div>
        <div><span>Protein</span><strong data-preview-value="protein">0</strong><small> g per serving</small></div>
        <div><span>Carbs</span><strong data-preview-value="carbs">0</strong><small> g per serving</small></div>
        <div><span>Fat</span><strong data-preview-value="fat">0</strong><small> g per serving</small></div>
    </div>
    <p class="nutrition-preview-status" data-nutrition-preview-status>Choose a USDA record and enter its edible weight to preview nutrition.</p>

    </section>

    <div class="actions">
        <button class="btn" type="submit">{{ $submitLabel }}</button>
        <a class="btn btn--secondary" href="{{ route('admin.recipes.index') }}">Cancel</a>
    </div>
</form>

@push('scripts')
<script>
    (() => {
        const imageInput = document.querySelector('[data-recipe-image]');
        if (imageInput) {
            imageInput.addEventListener('change', () => {
                const file = imageInput.files[0];
                if (!file) return;
                const allowed = ['image/jpeg', 'image/png', 'image/webp'];
                if (!allowed.includes(file.type)) {
                    imageInput.value = '';
                    alert('Choose a JPEG, PNG, or WebP image. HEIC and GIF files are not supported.');
                } else if (file.size > 5 * 1024 * 1024) {
                    imageInput.value = '';
                    alert('Choose an image no larger than 5 MB.');
                }
            });
        }

        const rows = document.getElementById('ingredientRows');
        const addButton = document.getElementById('addIngredient');
        const preview = document.querySelector('[data-nutrition-preview]');
        const previewStatus = document.querySelector('[data-nutrition-preview-status]');
        const nutrientKeys = ['calories', 'protein', 'carbs', 'fat'];
        let nextIndex = {{ count($formIngredients) }};

        rows.querySelectorAll('[data-nutrition-per-100g]').forEach(row => {
            try { row._nutritionPer100g = JSON.parse(row.getAttribute('data-nutrition-per-100g')); } catch (_) { row._nutritionPer100g = null; }
        });

        // Same weight conversions as RecipeNutritionService::gramsFor, so the live preview and the saved result agree.
        const gramsPerUnit = { g: 1, gram: 1, grams: 1, kg: 1000, kilogram: 1000, kilograms: 1000, mg: 0.001, milligram: 0.001, milligrams: 0.001, oz: 28.3495, ounce: 28.3495, ounces: 28.3495, lb: 453.592, lbs: 453.592, pound: 453.592, pounds: 453.592 };
        const parseQuantity = (text) => {
            const value = String(text || '').trim();
            if (value !== '' && Number.isFinite(Number(value))) return Number(value);
            let m = value.match(/^(\d+)\s*\/\s*(\d+)$/);
            if (m && Number(m[2]) !== 0) return Number(m[1]) / Number(m[2]);
            m = value.match(/^(\d+)\s+(\d+)\s*\/\s*(\d+)$/);
            if (m && Number(m[3]) !== 0) return Number(m[1]) + Number(m[2]) / Number(m[3]);
            return null;
        };
        const rowGrams = (row) => {
            const typed = Number(row.querySelector('input[name$="[nutrition_grams]"]')?.value);
            if (Number.isFinite(typed) && typed > 0) return typed;
            const quantity = parseQuantity(row.querySelector('input[name$="[quantity]"]')?.value);
            const factor = gramsPerUnit[String(row.querySelector('input[name$="[unit]"]')?.value || '').trim().toLowerCase()];
            return quantity !== null && quantity > 0 && factor ? quantity * factor : null;
        };

        const updateNutritionPreview = () => {
            const totals = Object.fromEntries(nutrientKeys.map(key => [key, 0]));
            const rowList = [...rows.querySelectorAll('[data-ingredient-row]')];
            let counted = 0;
            let linked = 0;
            rowList.forEach(row => {
                const nutrients = row._nutritionPer100g;
                if (!nutrients) return;
                linked++;
                const weight = rowGrams(row);
                if (weight === null) return;
                counted++;
                nutrientKeys.forEach(key => { totals[key] += (Number(nutrients[key]) || 0) * weight / 100; });
            });
            const servings = Math.max(1, Number(document.getElementById('servings')?.value) || 1);
            nutrientKeys.forEach(key => {
                const value = Math.round(totals[key] / servings * 100) / 100;
                preview.querySelector(`[data-preview-value="${key}"]`).textContent = value;
            });
            const total = rowList.length;
            if (!linked) previewStatus.textContent = 'No ingredient is connected to a USDA food yet, so there is nothing to add up. Use "Search USDA" on an ingredient.';
            else if (counted < linked) previewStatus.textContent = `Counting ${counted} of ${total} ingredients. Enter a weight in grams (or a quantity in g, kg, oz or lb) for the connected ones that are missing it.`;
            else if (counted < total) previewStatus.textContent = `Counting ${counted} of ${total} ingredients. The rest are not connected to USDA yet, so these numbers are lower than the real dish.`;
            else previewStatus.textContent = `All ${total} ingredients counted. The saved recipe uses the server-calculated result.`;
        };


        const suggestions = new Map();
        // Connects one ingredient row to a USDA food and refreshes the preview.
        const applyFood = (row, food) => {
            suggestions.delete(row); // a stale suggestion must never overwrite this choice later
            row.querySelector('[data-fdc-id]').value = food.fdc_id;
            const savedFoodId = row.querySelector('[data-food-id]');
            if (savedFoodId) savedFoodId.value = ''; // the USDA food now replaces any earlier link
            row._nutritionPer100g = food.nutrients_per_100g || {};
            // A plain weight quantity ("2 kg") already gives the weight; otherwise pre-fill the USDA serving in grams, else 100 g.
            const weightInput = row.querySelector('input[name$="[nutrition_grams]"]');
            const servingUnit = String(food.serving_size_unit || '').toLowerCase();
            const servingInGrams = ['g', 'gram', 'grams'].includes(servingUnit) && Number(food.serving_size) > 0;
            let guessedWeight = false;
            if (weightInput && !Number(weightInput.value) && rowGrams(row) === null) { weightInput.value = servingInGrams ? Number(food.serving_size) : 100; guessedWeight = true; }
            const results = row.querySelector('[data-nutrition-results]');
            const selected = document.createElement('p');
            selected.className = 'nutrition-selected';
            selected.textContent = `Selected: ${food.description} (FDC ${food.fdc_id}).`;
            results.replaceChildren(selected);
            updateNutritionPreview();
            return guessedWeight;
        };


        // "What to type" hints: choosing an ingredient fills the USDA search box with words USDA understands
        // (for example "whole peppercorns" becomes "spices pepper black"). Nothing is searched until you press the button.
        const usdaHints = @json(config('usda_search_hints'));
        const hintFor = (name) => {
            const key = String(name || '').trim().toLowerCase();
            if (!key) return null;
            return usdaHints[key] || usdaHints[key.endsWith('s') ? key.slice(0, -1) : key + 's'] || null;
        };
        const applyHint = (row) => {
            const box = row.querySelector('[data-nutrition-query]');
            const note = row.querySelector('[data-usda-hint]');
            const name = row.querySelector('input[name$="[name]"]').value;
            const hint = hintFor(name);
            // Never overwrite something the admin typed, and leave rows that are already connected alone.
            if (!row._queryTouched && !row.querySelector('[data-fdc-id]').value) box.value = hint ? hint.search : name.trim();
            if (note) {
                if (hint && !row.querySelector('[data-fdc-id]').value) {
                    note.textContent = `Suggested search: "${hint.search}".${hint.tip ? ' ' + hint.tip : ''} Press Search USDA, then check the name and the kcal per 100 g.`;
                    note.hidden = false;
                } else {
                    note.textContent = '';
                    note.hidden = true;
                }
            }
        };

        // "Search USDA": plain foods first, records with every nutrient on top, quick words to narrow the search.
        const refineWords = ['raw', 'cooked', 'meat and skin', 'meat only', 'dried'];
        const runUsdaSearch = (row, includeBrands, extraWord = '') => {
            const input = row.querySelector('[data-nutrition-query]');
            if (extraWord && !input.value.toLowerCase().includes(extraWord)) input.value = `${input.value.trim()} ${extraWord}`.trim();
            const query = input.value.trim();
            const results = row.querySelector('[data-nutrition-results]');
            if (query.length < 2) { results.textContent = 'Enter at least two characters to search USDA.'; return; }
            results.textContent = 'Searching USDA...';
            const params = new URLSearchParams({ query });
            if (includeBrands) params.set('brands', '1');
            const brandToggle = () => {
                const toggle = document.createElement('button');
                toggle.type = 'button'; toggle.className = 'btn btn--secondary btn--small';
                toggle.textContent = includeBrands ? 'Only plain foods' : 'Include store brands too';
                toggle.addEventListener('click', () => runUsdaSearch(row, !includeBrands));
                return toggle;
            };
            fetch(`{{ route('admin.nutrition.search') }}?${params}`, { headers: { Accept: 'application/json' } })
                .then(async response => {
                    const isJson = response.headers.get('content-type')?.includes('application/json');
                    const payload = isJson ? await response.json() : null;
                    if (!response.ok) throw new Error(payload?.message || (response.status === 503 ? 'USDA search is unavailable. Check the backend USDA_API_KEY configuration.' : `USDA search failed (HTTP ${response.status}).`));
                    if (!payload) throw new Error('USDA search returned an unexpected response.');
                    return payload;
                })
                .then(({ foods }) => {
                    const intro = document.createElement('p');
                    intro.className = 'nutrition-results-intro';
                    intro.textContent = foods.length
                        ? (includeBrands ? 'Showing everything, store brands included. Records with every nutrient come first.' : 'Showing plain USDA foods (SR Legacy and Foundation). Records with every nutrient come first. Narrow the search with the buttons below.')
                        : 'No results. Try fewer or simpler words' + (includeBrands ? '.' : ', or include store brands.');
                    const tools = document.createElement('div');
                    tools.className = 'search-tools';
                    refineWords.forEach(word => {
                        const chip = document.createElement('button');
                        chip.type = 'button'; chip.className = 'chip';
                        chip.textContent = `+ ${word}`;
                        chip.addEventListener('click', () => runUsdaSearch(row, includeBrands, word));
                        tools.append(chip);
                    });
                    tools.append(brandToggle());
                    let bestMarked = false;
                    const items = foods.map(food => {
                        const button = document.createElement('button');
                        button.type = 'button'; button.className = 'nutrition-result';
                        const title = document.createElement('strong');
                        title.textContent = food.description || 'Unnamed USDA food';
                        if (food.complete && !bestMarked) {
                            bestMarked = true;
                            const best = document.createElement('span');
                            best.className = 'badge badge--success'; best.textContent = 'Best match';
                            title.append(' ', best);
                        }
                        const metadata = document.createElement('span');
                        metadata.className = 'nutrition-result-meta';
                        metadata.textContent = [food.data_type || 'USDA record', food.brand_owner || 'Generic / no brand listed', `FDC ${food.fdc_id}`, food.complete ? 'All nutrients' : 'Some nutrients missing'].join(' | ');
                        const nutrients = document.createElement('span');
                        nutrients.className = 'nutrition-result-nutrients';
                        const values = food.nutrients_per_100g || {};
                        nutrients.textContent = `${values.calories ?? 0} kcal | ${values.protein ?? 0} g protein per 100 g`;
                        button.append(title, metadata, nutrients);
                        button.addEventListener('click', () => applyFood(row, food));
                        return button;
                    });
                    results.replaceChildren(intro, tools, ...items);
                })
                .catch(error => { results.textContent = error.message || 'Could not search USDA.'; });
        };

        // "Suggest USDA matches": proposals only. Nothing is connected until the admin accepts it.
        // A connected food is "incomplete" when its USDA record has no value for one of the seven tracked nutrients.
        const allNutrients = ['calories', 'protein', 'carbs', 'fat', 'fiber', 'sodium', 'sugar'];
        const foodHasGaps = (row) => {
            const nutrients = row._nutritionPer100g;
            if (!nutrients) return false;
            if (Array.isArray(nutrients.available_nutrients)) return allNutrients.some(key => !nutrients.available_nutrients.includes(key));
            return !allNutrients.every(key => key in nutrients);
        };
        const suggestButton = document.querySelector('[data-suggest-usda]');
        const suggestStatus = document.querySelector('[data-suggest-status]');
        const showSuggestion = (row, food) => {
            const results = row.querySelector('[data-nutrition-results]');
            const card = document.createElement('div');
            card.className = 'suggestion';
            const text = document.createElement('span');
            const title = document.createElement('strong');
            title.textContent = food.description;
            const note = document.createElement('small');
            note.className = 'meta';
            const lead = food.replaces ? 'Better match than the current food' : 'Suggested';
            const gaps = food.complete === false ? ' This record also has gaps.' : '';
            note.textContent = food.source === 'other_recipes'
                ? `${lead}: already used for this ingredient in ${food.uses} other recipe${food.uses === 1 ? '' : 's'} (FDC ${food.fdc_id}).${gaps}`
                : `${lead}: USDA ${food.data_type || 'record'} (FDC ${food.fdc_id}) with every nutrient filled in. Check it fits the ingredient.${gaps}`;
            text.append(title, document.createElement('br'), note);
            const use = document.createElement('button');
            use.type = 'button'; use.className = 'btn btn--secondary btn--small'; use.textContent = 'Use this';
            use.addEventListener('click', () => applyFood(row, food));
            card.append(text, use);
            results.replaceChildren(card);
            suggestions.set(row, food);
        };
        if (suggestButton) {
            suggestButton.addEventListener('click', async () => {
                const pending = [...rows.querySelectorAll('[data-ingredient-row]')].filter(row =>
                    row.querySelector('input[name$="[name]"]').value.trim().length >= 2
                    && (!row.querySelector('[data-fdc-id]').value || foodHasGaps(row)));
                if (!pending.length) { suggestStatus.textContent = 'Every ingredient is connected to a USDA food that has all nutrients.'; return; }
                suggestStatus.textContent = 'Looking for matches...';
                suggestButton.disabled = true;
                try {
                    const params = new URLSearchParams();
                    pending.slice(0, 15).forEach(row => {
                        const name = row.querySelector('input[name$="[name]"]').value.trim();
                        params.append('names[]', name);
                        const fdc = row.querySelector('[data-fdc-id]').value;
                        if (fdc) params.append(`current[${name}]`, fdc); // so the server never re-suggests the food already there
                    });
                    const response = await fetch(`{{ route('admin.nutrition.suggest') }}?${params}`, { headers: { Accept: 'application/json' } });
                    const payload = await response.json();
                    if (!response.ok) throw new Error(payload.message || 'Could not look up suggestions.');
                    let found = 0;
                    pending.slice(0, 15).forEach(row => {
                        const food = payload.suggestions[row.querySelector('input[name$="[name]"]').value.trim()];
                        if (food) { showSuggestion(row, food); found++; }
                    });
                    suggestStatus.textContent = found
                        ? `${found} suggestion${found === 1 ? '' : 's'} below. Review each one, then press "Use this", or accept them all.`
                        : 'No suggestions found. Use "Search USDA" on each ingredient.';
                    if (found) acceptAll.hidden = false;
                } catch (error) {
                    suggestStatus.textContent = error.message || 'Could not look up suggestions.';
                } finally { suggestButton.disabled = false; }
            });
        }
        const acceptAll = document.querySelector('[data-accept-suggestions]');
        if (acceptAll) acceptAll.addEventListener('click', () => {
            let guesses = 0;
            [...suggestions].forEach(([row, food]) => { if (applyFood(row, food)) guesses++; });
            suggestions.clear();
            acceptAll.hidden = true;
            suggestStatus.textContent = guesses
                ? `Suggestions applied. ${guesses} weight${guesses === 1 ? ' was' : 's were'} pre-filled as a 100 g guess because the unit is not a weight. Please check them.`
                : 'Suggestions applied. Check the preview below, then save.';
        });

        const rowMarkup = (index) => `
            <div class="ingredient-row" data-ingredient-row data-nutrition-per-100g="">
                <div class="field"><label>Ingredient *</label><input name="ingredients[${index}][name]" required list="ingredient-names" autocomplete="off" placeholder="e.g. Chicken"></div>
                <div class="field"><label>Quantity</label><input name="ingredients[${index}][quantity]" placeholder="e.g. 500"></div>
                <div class="field"><label>Unit</label><input name="ingredients[${index}][unit]" placeholder="e.g. g, cup, pcs"></div>
                <div class="field"><label>USDA food record</label><input data-nutrition-query placeholder="Search USDA food"><p class="help usda-hint" data-usda-hint hidden></p><button class="btn btn--secondary btn--small" type="button" data-search-nutrition>Search USDA</button><div data-nutrition-results class="nutrition-results" aria-live="polite"></div></div>
                <div class="field"><label>USDA FDC ID</label><input data-fdc-id name="ingredients[${index}][nutrition_fdc_id]" type="number" min="1" placeholder="Select a search result"></div>
                <div class="field"><label>Ingredient weight (g)</label><input name="ingredients[${index}][nutrition_grams]" type="number" min="0.001" step="0.001" placeholder="e.g. 500"><p class="help">Use the actual edible weight for this recipe.</p></div>
                <div class="field ingredient-actions"><input type="hidden" name="ingredients[${index}][is_substitute]" value="0"><button class="btn btn--secondary btn--small" type="button" data-toggle-alternatives>Show alternative</button><button class="btn btn--danger btn--small" type="button" data-remove-ingredient>Remove</button></div>
                <div class="field full" data-alternatives><label>Alternative ingredients</label><div data-alternative-list class="help" aria-live="polite"></div><div data-alternative-form class="alt-form"><div><label>Ingredient</label><input data-alternative-name placeholder="e.g. Tofu"></div><div><label>Quantity</label><input data-alternative-quantity placeholder="Same"></div><div><label>Unit</label><input data-alternative-unit placeholder="Same"></div><button class="btn btn--secondary btn--small" type="button" data-add-alternative>Add ingredient</button><button class="btn btn--secondary btn--small" type="button" data-hide-alternative-form>Hide</button></div></div>
            </div>`;

        const addAlternative = (row, name, quantity = '', unit = '', fdcId = '', grams = '') => {
            const index = nextIndex++;
            const list = row.querySelector('[data-alternative-list]');
            const item = document.createElement('div');
            item.className = 'alternative-item';
            const label = document.createElement('strong');
            label.textContent = name;
            const details = document.createElement('span');
            details.textContent = `${quantity || 'same'} ${unit || ''}`;
            const remove = document.createElement('button');
            remove.type = 'button'; remove.className = 'btn btn--danger btn--small'; remove.textContent = 'Remove'; remove.dataset.removeAlternative = '';
            item.append(label, details, remove);
            [['name', name], ['quantity', quantity], ['unit', unit], ['nutrition_fdc_id', fdcId], ['nutrition_grams', grams], ['is_substitute', '1']].forEach(([field, value]) => {
                if (value === '' && (field === 'nutrition_fdc_id' || field === 'nutrition_grams')) return;
                const input = document.createElement('input');
                input.type = 'hidden'; input.name = `ingredients[${index}][${field}]`; input.value = value;
                item.appendChild(input);
            });
            list.appendChild(item);
        };

        const groupSavedAlternatives = () => {
            let mainRow = null;
            [...rows.querySelectorAll('[data-ingredient-row]')].forEach((row) => {
                const substitute = row.querySelector('input[name$="[is_substitute]"]')?.value === '1';
                if (!substitute) {
                    mainRow = row;
                    return;
                }
                if (!mainRow) return;
                const name = row.querySelector('input[name$="[name]"]').value;
                const quantity = row.querySelector('input[name$="[quantity]"]').value;
                const unit = row.querySelector('input[name$="[unit]"]').value;
                const fdcId = row.querySelector('input[name$="[nutrition_fdc_id]"]')?.value || '';
                const grams = row.querySelector('input[name$="[nutrition_grams]"]')?.value || '';
                addAlternative(mainRow, name, quantity, unit, fdcId, grams);
                row.remove();
            });
        };

        const updateAlternativeVisibility = (row, visible) => {
            const section = row.querySelector('[data-alternatives]');
            const button = row.querySelector('[data-toggle-alternatives]');
            if (!section || !button) return;

            section.hidden = !visible;
            button.textContent = visible ? 'Hide alternative' : 'Show alternative';
        };

        groupSavedAlternatives();

        [...rows.querySelectorAll('[data-ingredient-row]')].forEach((row) => {
            const section = row.querySelector('[data-alternatives]');
            const hasItems = section && section.querySelectorAll('.alternative-item').length > 0;
            updateAlternativeVisibility(row, hasItems);
        });

        addButton.addEventListener('click', () => {
            rows.insertAdjacentHTML('beforeend', rowMarkup(nextIndex++));
            const newRow = rows.lastElementChild;
            updateAlternativeVisibility(newRow, false);
            newRow.querySelector('input').focus();
        });

        rows.addEventListener('click', (event) => {
            const toggleButton = event.target.closest('[data-toggle-alternatives]');
            if (toggleButton) {
                const row = toggleButton.closest('[data-ingredient-row]');
                const section = row.querySelector('[data-alternatives]');
                const nextVisible = section.hidden;
                updateAlternativeVisibility(row, nextVisible);
                return;
            }
            const addAlternativeButton = event.target.closest('[data-add-alternative]');
            if (addAlternativeButton) {
                const row = addAlternativeButton.closest('[data-ingredient-row]');
                const form = row.querySelector('[data-alternative-form]');
                const nameInput = form.querySelector('[data-alternative-name]');
                const name = nameInput.value.trim();
                if (name.length < 2) { nameInput.focus(); return; }
                addAlternative(row, name, form.querySelector('[data-alternative-quantity]').value.trim(), form.querySelector('[data-alternative-unit]').value.trim());
                form.querySelectorAll('input').forEach((input) => { input.value = ''; });
                updateAlternativeVisibility(row, true);
                return;
            }
            const hideAlternativeButton = event.target.closest('[data-hide-alternative-form]');
            if (hideAlternativeButton) {
                const row = hideAlternativeButton.closest('[data-ingredient-row]');
                updateAlternativeVisibility(row, false);
                return;
            }
            if (event.target.closest('[data-remove-alternative]')) {
                event.target.closest('.alternative-item').remove();
                return;
            }
            const searchButton = event.target.closest('[data-search-nutrition]');
            if (searchButton) {
                runUsdaSearch(searchButton.closest('[data-ingredient-row]'), false);
                return;
            }
            if (!event.target.matches('[data-remove-ingredient]')) return;
            const allRows = rows.querySelectorAll('[data-ingredient-row]');
            if (allRows.length === 1) {
                allRows[0].querySelector('input[name$="[name]"]').focus();
                return;
            }
            const removedRow = event.target.closest('[data-ingredient-row]');
            suggestions.delete(removedRow);
            removedRow.remove();
            updateNutritionPreview();
        });

        rows.addEventListener('input', event => {
            if (event.target.matches('input[name$="[name]"]')) {
                const changedRow = event.target.closest('[data-ingredient-row]');
                suggestions.delete(changedRow);
                if (hintFor(event.target.value)) applyHint(changedRow); // a known name (typed in full or picked from the list)
            }
            if (event.target.matches('[data-nutrition-query]')) event.target.closest('[data-ingredient-row]')._queryTouched = true;
            if (event.target.matches('input[name$="[nutrition_grams]"], input[name$="[quantity]"], input[name$="[unit]"]')) updateNutritionPreview();
        });
        rows.addEventListener('change', event => {
            if (event.target.matches('input[name$="[name]"]')) applyHint(event.target.closest('[data-ingredient-row]'));
        });
        // Rows already on the page that are not connected yet start with the hint too.
        rows.querySelectorAll('[data-ingredient-row]').forEach(row => { if (!row.querySelector('[data-fdc-id]').value) applyHint(row); });
        document.getElementById('servings').addEventListener('input', updateNutritionPreview);
        updateNutritionPreview();
    })();
</script>
@endpush
