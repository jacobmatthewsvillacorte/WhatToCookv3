# Meal-planning lifecycle

**Read this on day 4.** It is the core user journey: generate, review, save, cook, history.

## Read in this order

1. `MealPlanBatchController::generate` (draft creation).
2. `Services/DeterministicMealRanker.php`, `Services/ChildMealPlanner.php`.
3. `MealPlanBatchController::show`, `summary`, `updateMeal`, `save`, `discard`.
4. `MealPlanController::preflight`, `complete`, `completeWithoutDeduction`.
5. Frontend: `plan-setup`, `plan-review`, `meal-details`, `cooking` pages.

## State machine

```mermaid
stateDiagram-v2
  [*] --> draft: POST /meal-plan-batches/generate
  draft --> draft: PATCH meal (swap), add shortages, record purchases
  draft --> saved: POST .../save (meals become scheduled)
  draft --> discarded: DELETE batch (draft meals deleted)
  saved --> completed: POST /meal-plans/{id}/complete or /complete-without-deduction
```

Two status fields:

| Entity | Values |
| --- | --- |
| `meal_plan_batches.status` | `draft`, `saved`, `discarded` |
| `meal_plans.status` | `draft`, `scheduled`, `completed` |

Drafts are invisible on the calendar. Completed meals are immutable.

## Step by step

**1. Generate** (`POST /meal-plan-batches/generate`). Validates the range, meal types, diners, time budget, leftover strategy and per-day attendance. In one transaction it creates a draft batch, then for each day:

```text
roster for that day's diners
  -> ChildMealPlanner (age band and portions from birth date on that day)
  -> DeterministicMealRanker::rank(catalogue, profiles, pantry, history, options, alreadyChosen, date)
       1. drop unsafe recipes (allergy, diet, young-child rules)
       2. drop over-budget recipes if time preference is strict
       3. score: pantry match, expiring items, nutrition, likes/dislikes, repeat penalty
       4. sort by score, then recipe id
  -> create a draft meal_plan with selection_reason (why_chosen)
```

If no recipe is safe for a day, the request fails with 422 and names the date.

**2. Review** (`GET /meal-plan-batches/{id}`). Returns drafts, a summary (`ready_count`, per-ingredient `ready | low_stock | missing | needs_review`), scheduling conflicts and personal-diner conflicts. Draft meals can be swapped (`PATCH`). Shortages go to the shopping list; purchases go to the pantry and the summary is recomputed.

**3. Save** (`POST .../save`). Conflicts with already scheduled meals need an explicit `conflict_action`: `keep_existing` or `replace_conflicting`. Drafts then become `scheduled`.

**4. Preflight** (`GET /meal-plans/{id}/preflight`). Same `RecipeMatcher` as the planner, against the pantry of the meal's scope. Returns `can_cook_from_pantry`.

**5. Cook** (`POST /meal-plans/{id}/complete`). In a transaction: re-check readiness, deduct from compatible pantry lots using the matcher's reverse conversion, mark `completed`, write one `meal_history` row. Alternatively `complete-without-deduction` writes history only.

## Rules to preserve

- Safety exclusion happens before any scoring.
- A draft never changes the pantry. Only cooking and recorded purchases do.
- Deduction touches only the meal's own scope (personal or family).
- Deduction and preflight must use the same matcher so what the user was shown is what is removed.
- **Saving a draft** checks safety once per (diners, date), using each meal's own date, and claims the draft atomically (`status draft → saved` in one `UPDATE`), so a double tap cannot save it twice.
- **Side dishes rotate:** the generator avoids the last 3 side dishes it picked (`SecondaryDishPlanner::forRecipe($main, $avoid)`), and falls back to the best suitable dish when all are recent.
- **Low sugar:** only diners whose `health_conditions` say diabetic or low sugar trigger the protein + vegetable filter (`LowSugarMealPolicy`).

## Health score and cravings (Home and Recipes)

`app/Services/MealInsights.php` explains each recipe so users can pick the healthiest option. Everything is computed from data already stored (per-serving `calories`, `protein`, `carbs`, `fat` on `recipes`, plus ingredient names). No outside service is involved.

**Health grade.** Starts at 50 points, each rule adds or removes points and records a reason the app shows:

| Rule | Points | Reason shown |
| --- | --- | --- |
| 3+ vegetables / 1–2 / none | +20 / +10 / −5 | "4 vegetables", "No vegetables" |
| Protein ≥ 8 g per 100 kcal / ≥ 5 g | +15 / +8 | "High protein", "Good protein" |
| ≤ 350 kcal / > 600 kcal per serving | +10 / −15 | "Lighter meal (220 kcal)", "High calorie (640 kcal)" |
| Fat > 50% / > 40% of calories | −15 / −5 | "High in fat", "Fairly high in fat" |
| Carbs > 60% of calories | −5 | "Mostly carbs" |
| Sugary ingredient (`LowSugarMealPolicy::SUGARY_PATTERN`) | −10 | "Contains added sugar" |

Grades: A ≥ 80, B ≥ 65, C ≥ 50, D ≥ 35, else E. The app labels them "Healthier choice", "Good choice", "Balanced", "Enjoy sometimes", "Occasional treat" and always says it is general guidance, not medical advice.

**Craving tags** (the chips on Home and Recipes): `quick` ≤ 30 min; `light` ≤ 350 kcal; `low_sugar` (shown as "Lower carb") needs nutrition data, no sugary ingredient and ≤ 30 g carbs; `kid_friendly` (shown as "Mild") not spicy (chili leaves are fine), not raw, not "hard". It is not an allergen or age check; household safety rules do that; `comfort` soups, stews and braises by name; `use_it_up` uses (whole-word match) a pantry item expiring today or in the next 3 days. Recipes without nutrition get no grade and sort last.

**Ranking on Home** (`frontend/src/app/shared/meal-insights.ts`): "For you" = 50% pantry match + 50% health score, so a healthy dish rises even if you need to shop for a little. "Healthiest" sorts by health score only. Tag chips filter. On Recipes the same chips go to the API (`craving`, `sort=healthiest`) so paging stays consistent.

**Dates:** "expires in N days" is counted from the device's date (`today` param), because the server runs on UTC.

## Removed legacy endpoint

`POST /meal-plans/generate` created scheduled meals directly, bypassing review. It has been deleted along with `MealPlanController::generate` and its separate ranking code. If you see an old client calling it, switch it to the batch flow above.

## Tests that document this

`MealPlanBatchApiTest`, `MealPlanBatchReliabilityTest`, `MealPlanCookingPreflightApiTest`, `MealPlanningApiTest`, `MealPlanCarbApiTest`, `Unit/DeterministicMealRankerTest`, `Unit/SecondaryDishPlannerTest`, `ConfirmedPurchaseApiTest`, `Unit/MealInsightsTest`, `MealInsightsApiTest`.
