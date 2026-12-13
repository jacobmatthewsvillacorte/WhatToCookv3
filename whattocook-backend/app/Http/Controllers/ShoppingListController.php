<?php

namespace App\Http\Controllers;

use App\Models\FamilyMember;
use App\Models\PantryItem;
use App\Models\Recipe;
use App\Models\ShoppingList;
use App\Services\RecipeMatcher;
use App\Services\ConfirmedPurchaseService;
use App\Services\ShoppingListAggregationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ShoppingListController extends Controller
{
    use \App\Http\Controllers\Concerns\AuthorisesFamilyAccess;

    public function index(Request $request)
    {
        return response()->json($this->visibleTo($request)->get());
    }

    public function destroyPurchased(Request $request)
    {
        // Only the list in view: personal by default, or one household with ?family_id=.
        $familyId = $request->validate(['family_id' => 'nullable|integer|exists:families,id'])['family_id'] ?? null;
        $this->canUseFamily($request, $familyId);
        $deleted = ShoppingList::query()->where('is_purchased', true)->when(
            $familyId === null,
            fn ($items) => $items->where('user_id', $request->user()->id)->whereNull('family_id'),
            fn ($items) => $items->where('family_id', $familyId),
        )->delete();

        return response()->json(['deleted' => $deleted, 'message' => $deleted ? "Deleted {$deleted} bought item".($deleted === 1 ? '' : 's').'.' : 'There are no bought items to delete.']);
    }

    public function store(Request $request)
    {
        $data = $this->data($request);

        $item = app(ShoppingListAggregationService::class)->add(
            $request->user()->id, $data['family_id'] ?? null, $data['ingredient_name'], $data['quantity'] ?? null, $data['unit'] ?? null,
        );

        return response()->json($item, $item->wasRecentlyCreated ? 201 : 200);
    }

    public function update(Request $request, ShoppingList $shoppingList)
    {
        $this->owns($request, $shoppingList);
        $this->rejectScopeChange($request, $shoppingList->family_id);
        $data = $this->data($request, true);
        unset($data['family_id']);
        // Changing the amount or unit must also refresh the "Buy: ..." suggestion shown on the list, or the row keeps the old number.
        if (array_key_exists('quantity', $data) || array_key_exists('unit', $data)) {
            $suggestion = app(\App\Services\ShoppingQuantitySuggestionService::class)->suggest(
                array_key_exists('quantity', $data) ? $data['quantity'] : $shoppingList->quantity,
                array_key_exists('unit', $data) ? $data['unit'] : $shoppingList->unit,
            );
            $data += [
                'purchase_quantity' => $suggestion['quantity'] === null ? null : (string) $suggestion['quantity'],
                'purchase_unit' => $suggestion['unit'],
                'purchase_note' => $suggestion['note'],
            ];
        }
        // Renaming (or changing the unit) so it equals another open row of the same list would leave two rows
        // for one ingredient: fold this one into the existing row instead.
        $name = $data['ingredient_name'] ?? $shoppingList->ingredient_name;
        $unit = array_key_exists('unit', $data) ? $data['unit'] : $shoppingList->unit;
        $twin = ShoppingList::query()
            ->where('id', '!=', $shoppingList->id)
            ->where('is_purchased', false)
            ->where('family_id', $shoppingList->family_id)
            ->when($shoppingList->family_id === null, fn ($q) => $q->where('user_id', $shoppingList->user_id))
            ->whereRaw('LOWER(ingredient_name) = ?', [mb_strtolower(trim($name))])
            ->whereRaw("LOWER(COALESCE(unit, '')) = ?", [mb_strtolower(trim((string) $unit))])
            ->first();
        if ($twin && ! $shoppingList->is_purchased) {
            $merged = app(ShoppingListAggregationService::class)->add(
                $shoppingList->user_id, $shoppingList->family_id, $name,
                array_key_exists('quantity', $data) ? $data['quantity'] : $shoppingList->quantity, $unit,
            );
            if ($merged->id !== $shoppingList->id) {
                $shoppingList->delete();
            }

            return response()->json($merged->fresh());
        }
        $shoppingList->update($data);

        return response()->json($shoppingList->fresh());
    }

    public function confirmPurchase(Request $request, ShoppingList $shoppingList, ConfirmedPurchaseService $purchases)
    {
        $this->owns($request, $shoppingList);
        $data = $request->validate([
            // This intentional acknowledgement is the safety boundary: a
            // purchased checkbox never creates pantry stock by itself.
            'confirmed' => ['required', 'accepted'],
            'name' => 'sometimes|string|max:255', 'quantity' => 'sometimes|numeric|gt:0|max:999999999.999',
            'unit' => 'sometimes|string|max:50', 'purchase_date' => 'sometimes|date', 'expiry_date' => 'sometimes|nullable|date',
            'freshness_review_date' => 'sometimes|nullable|date',
            'purchase_source' => ['sometimes', Rule::in(['supermarket', 'sari_sari_store', 'wet_market', 'homegrown', 'leftover', 'unknown'])],
            'storage_type' => ['sometimes', Rule::in(['room_temperature', 'refrigerated', 'frozen', 'other', 'unknown'])],
            'freshness_condition' => ['sometimes', Rule::in(['fresh', 'good', 'uncertain', 'unknown'])],
        ]);

        return DB::transaction(function () use ($request, $shoppingList, $data, $purchases) {
            $item = ShoppingList::lockForUpdate()->findOrFail($shoppingList->id);
            abort_if($item->is_purchased, 422, 'This purchase was already confirmed.');
            $pantry = $purchases->record($item, $data, $request->user()->id);
            $item->update(['is_purchased' => true]);
            return response()->json(['shopping_item' => $item->fresh(), 'pantry_item' => $pantry, 'message' => 'Purchase confirmed and added to the correct pantry.']);
        });
    }

    public function destroy(Request $request, ShoppingList $shoppingList)
    {
        $this->owns($request, $shoppingList);
        $shoppingList->delete();

        return response()->noContent();
    }

    public function destroyAll(Request $request)
    {
        $familyId = $request->validate(['family_id' => 'nullable|integer|exists:families,id'])['family_id'] ?? null;
        $this->canUseFamily($request, $familyId);

        $query = ShoppingList::query()->when(
            $familyId === null,
            fn ($items) => $items->where('user_id', $request->user()->id)->whereNull('family_id'),
            fn ($items) => $items->where('family_id', $familyId),
        );
        $deleted = $query->delete();

        return response()->json([
            'deleted' => $deleted,
            'message' => $deleted
                ? "Deleted {$deleted} shopping list item".($deleted === 1 ? '' : 's').'.'
                : 'There are no items to delete from this list.',
        ]);
    }

    /**
     * What the pantry says about each ingredient of a recipe, scaled to the servings being cooked, plus whether
     * the item is already on the open shopping list (so the app does not offer to add it twice).
     */
    public function pantryCheck(Request $request, Recipe $recipe, RecipeMatcher $matcher)
    {
        $data = $request->validate(['family_id' => 'nullable|integer|exists:families,id', 'servings' => 'nullable|integer|min:1|max:100']);
        $familyId = $data['family_id'] ?? null;
        $this->canUseFamily($request, $familyId);

        $servings = isset($data['servings']) ? (int) $data['servings'] : null;
        $rows = $this->statusRows($request, $recipe, $matcher, $familyId, $servings, app(\App\Services\SubstituteService::class)->blockedTermsFor($request->user()->id, $familyId));
        // Same key the list merges on (name ignoring case + unit), with the amount already there.
        $listKey = fn (?string $name, ?string $unit) => $this->listKey($name, $unit);
        $onList = [];
        foreach ($this->openListQuery($request, $familyId)->get(['ingredient_name', 'quantity', 'unit']) as $item) {
            $key = $listKey($item->ingredient_name, $item->unit);
            $onList[$key] = is_numeric($item->quantity) && is_numeric($onList[$key] ?? 0)
                ? (float) ($onList[$key] ?? 0) + (float) $item->quantity
                : ($onList[$key] ?? $item->quantity);
        }

        return response()->json([
            'scope' => $familyId ? 'family' : 'personal',
            'servings' => $servings ?? $recipe->servings,
            'ingredients' => $rows->map(fn (array $row) => [
                'name' => $row['name'],
                'quantity' => $row['quantity'],
                'required_quantity' => $row['required_quantity'],
                'unit' => $row['unit'],
                'status' => $row['status'],
                'pantry_quantity' => $row['pantry_quantity'],
                'missing_quantity' => $row['missing_quantity'],
                'is_staple' => (bool) ($row['is_staple'] ?? false),
                'substitute_options' => $row['substitute_options'] ?? [],
                'on_list' => array_key_exists($listKey($row['name'], $row['unit']), $onList),
                'list_quantity' => ($onList[$listKey($row['name'], $row['unit'])] ?? null) === null ? null : (string) $onList[$listKey($row['name'], $row['unit'])],
            ])->values(),
        ]);
    }

    /**
     * Adds a recipe's ingredients to the personal or household shopping list.
     * Without 'names' it adds what the pantry cannot cover (as before); with 'names' it adds exactly those
     * ingredients. 'servings' scales the amounts to the meal being cooked.
     */
    public function generate(Request $request, Recipe $recipe, RecipeMatcher $matcher, ShoppingListAggregationService $shopping)
    {
        $data = $request->validate([
            'family_id' => 'nullable|integer|exists:families,id',
            'servings' => 'nullable|integer|min:1|max:100',
            'names' => 'nullable|array|max:100',
            'names.*' => 'string|max:255',
            // Ingredient name => the swap the cook chose for it. Only swaps the server itself would offer are accepted.
            'swaps' => 'nullable|array|max:100',
            'swaps.*' => 'string|max:255',
        ]);
        $familyId = $data['family_id'] ?? null;
        $this->canUseFamily($request, $familyId);

        $swaps = collect($data['swaps'] ?? [])->mapWithKeys(fn ($swap, $original) => [mb_strtolower(trim((string) $original)) => mb_strtolower(trim($swap))]);
        $rows = $this->statusRows(
            $request, $recipe, $matcher, $familyId, isset($data['servings']) ? (int) $data['servings'] : null,
            $swaps->isEmpty() ? null : app(\App\Services\SubstituteService::class)->blockedTermsFor($request->user()->id, $familyId),
        );
        if (array_key_exists('names', $data)) {
            $wanted = collect($data['names'])->map(fn ($name) => mb_strtolower(trim($name)))->all();
            $selected = $rows->filter(fn (array $row) => in_array(mb_strtolower(trim($row['name'])), $wanted, true));
        } else {
            // Add only what the list does not already cover: nothing if it has enough, the difference if it has some.
            $open = $this->openListQuantities($request, $familyId);
            // An ingredient with no measurable amount ("to taste") that the pantry does not have at all is still missing.
            $needed = $rows->filter(fn (array $row) => in_array($row['status'], ['low_stock', 'missing'], true)
                || ($row['status'] === 'needs_review' && ! ($row['available'] ?? true) && ($row['required_quantity'] ?? null) === null));
            $selected = $needed->filter(function (array $row) use ($open, &$overrides) {
                $key = $this->listKey($row['name'], $row['unit'] ?? null);
                if (! array_key_exists($key, $open)) {
                    return true;
                }
                $want = $this->wantedQuantity($row);
                $have = $open[$key];
                if (is_numeric($want) && $have !== null && (float) $want > $have + 0.0005) {
                    $overrides[$key] = round((float) $want - $have, 3);

                    return true;
                }

                return false;
            });
            $alreadyThere = $needed->count() - $selected->count();
        }

        $fromPantry = [];
        $created = $selected->map(function (array $row) use ($request, $familyId, $shopping, $swaps, &$overrides, &$fromPantry) {
            $swap = $swaps->get(mb_strtolower(trim($row['name'])));
            if ($swap !== null) {
                $option = collect($row['substitute_options'] ?? [])->first(fn (array $option) => mb_strtolower($option['name']) === $swap);
                // Never trust the client: a swap that is not one of the safe options for this meal's diners is refused.
                abort_if($option === null, 422, "\"{$swap}\" is not a safe swap for {$row['name']}.");
                if ($option['in_pantry']) {
                    $fromPantry[] = $option['name']; // already in the pantry: nothing to buy

                    return null;
                }

                return $shopping->add($request->user()->id, $familyId, $option['name'], $option['amount'], $option['unit']);
            }
            $quantity = $overrides[$this->listKey($row['name'], $row['unit'] ?? null)] ?? $this->wantedQuantity($row);

            return $shopping->add($request->user()->id, $familyId, $row['name'], $quantity, $row['unit'] ?? null);
        })->filter();

        $count = $created->pluck('id')->unique()->count();
        $swapNote = $fromPantry ? ' '.ucfirst(implode(', ', array_unique($fromPantry))).' is already in your pantry, so it was not added.' : '';
        $listName = $familyId ? 'household' : 'personal';
        if (array_key_exists('names', $data)) {
            $message = $count === 0 ? 'Nothing was added.' : 'Added '.$count.($count === 1 ? ' item' : ' items').' to your '.$listName.' shopping list.';
            $message .= $swapNote;
        } elseif ($count > 0) {
            $message = 'Added '.$count.($count === 1 ? ' missing item' : ' missing items').' to your '.$listName.' shopping list.'
                .(($alreadyThere ?? 0) > 0 ? ' '.$alreadyThere.' already on the list.' : '');
        } else {
            $message = ($alreadyThere ?? 0) > 0 ? 'Everything missing is already on your '.$listName.' shopping list.' : 'Nothing is missing. Your pantry covers this recipe.';
        }

        return response()->json(['items' => $created->values(), 'message' => $message, 'added' => $count, 'already_on_list' => $alreadyThere ?? 0], 201);
    }

    /** Ingredient rows with pantry status. Alternatives ("or use tofu") are optional extras, never shopped for. */
    private function statusRows(Request $request, Recipe $recipe, RecipeMatcher $matcher, ?int $familyId, int|float|null $servings, ?\Illuminate\Support\Collection $blockedTerms = null)
    {
        $pantry = PantryItem::where(fn ($query) => $familyId === null
            ? $query->where('user_id', $request->user()->id)->whereNull('family_id')
            : $query->where('family_id', $familyId))
            ->whereIn('freshness_status', ['fresh', 'review'])
            ->get();
        $recipe->load('ingredients');

        return $matcher->withStatus($matcher->match($recipe, $pantry, $servings, $blockedTerms));
    }

    /** A low-stock item only needs the shortfall; anything else is wanted in the full (scaled) amount. */
    private function wantedQuantity(array $row): mixed
    {
        return $row['status'] === 'low_stock'
            ? ($row['missing_quantity'] ?? $row['required_quantity'] ?? $row['quantity'])
            : ($row['required_quantity'] ?? $row['quantity']);
    }

    /** @return array<string, float|null> amount already on the open list per key (null when it is not a number) */
    private function openListQuantities(Request $request, ?int $familyId): array
    {
        $amounts = [];
        foreach ($this->openListQuery($request, $familyId)->get(['ingredient_name', 'quantity', 'unit']) as $item) {
            $key = $this->listKey($item->ingredient_name, $item->unit);
            if (! is_numeric($item->quantity) || (array_key_exists($key, $amounts) && $amounts[$key] === null)) {
                $amounts[$key] = null;
            } else {
                $amounts[$key] = ($amounts[$key] ?? 0.0) + (float) $item->quantity;
            }
        }

        return $amounts;
    }

    /** The key the list merges on: name ignoring case, plus unit. */
    private function listKey(?string $name, ?string $unit): string
    {
        return mb_strtolower(trim((string) $name)).'|'.mb_strtolower(trim((string) $unit));
    }

    /** @return array<string, true> keys of the open (unpurchased) rows on the list in view */
    private function openListKeys(Request $request, ?int $familyId): array
    {
        $keys = [];
        foreach ($this->openListQuery($request, $familyId)->get(['ingredient_name', 'unit']) as $item) {
            $keys[$this->listKey($item->ingredient_name, $item->unit)] = true;
        }

        return $keys;
    }

    /** Unpurchased items on the list in view: personal, or one household's. */
    private function openListQuery(Request $request, ?int $familyId)
    {
        return ShoppingList::where('is_purchased', false)->where(fn ($query) => $familyId === null
            ? $query->where('user_id', $request->user()->id)->whereNull('family_id')
            : $query->where('family_id', $familyId));
    }

    private function data(Request $request, bool $partial = false): array
    {
        $p = $partial ? 'sometimes|' : 'required|';
        $data = $request->validate(['ingredient_name' => $p.'string|max:255', 'quantity' => 'sometimes|nullable|string|max:255', 'unit' => 'sometimes|nullable|string|max:255', 'is_purchased' => 'sometimes|boolean', 'family_id' => 'sometimes|nullable|exists:families,id']);
        if (isset($data['quantity']) && is_numeric($data['quantity']) && (float) $data['quantity'] <= 0) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'quantity' => 'The quantity must be greater than zero.',
            ]);
        }
        $this->canUseFamily($request, $data['family_id'] ?? null);

        if (array_key_exists('ingredient_name', $data)) {
            $data['ingredient_name'] = app(\App\Services\IngredientCatalogService::class)->approvedCanonicalName($data['ingredient_name']) ?? trim($data['ingredient_name']);
        }
        if (array_key_exists('unit', $data) && $data['unit'] !== null) {
            $data['unit'] = app(ConfirmedPurchaseService::class)->normaliseUnit($data['unit']);
        }

        return $data;
    }

    private function owns(Request $request, ShoppingList $item): void
    {
        if ($item->family_id) {
            $this->canUseFamily($request, $item->family_id);

            return;
        } abort_unless($item->user_id === $request->user()->id, 403);
    }

    private function visibleTo(Request $request)
    {
        $familyIds = FamilyMember::where('user_id', $request->user()->id)->where('status', 'accepted')->pluck('family_id');

        return ShoppingList::where(fn ($query) => $query->where('user_id', $request->user()->id)->whereNull('family_id')->orWhereIn('family_id', $familyIds));
    }
}
