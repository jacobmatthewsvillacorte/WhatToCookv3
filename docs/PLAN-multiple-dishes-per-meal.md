# Plan: more than one dish (ulam) per meal slot

Written 2026-12-02. Nothing in this plan has been built.

## Why

Feedback: users should be able to choose freely, because a Filipino meal often has more than one ulam. The sources I found describe the core of a meal as ulam plus kanin, usually with gulay, and meals "often include a larger variety of side dishes" ([Philippine Star, Pinggang Pinoy](https://pressreader.com/philippines/the-philippine-star/20150731/281986081263147); [Culture Trip](https://theculturetrip.com/asia/philippines/articles/how-to-eat-like-a-true-filipino); [Purdue/UIowa Filipino tip sheet](https://extension.purdue.edu/county/jennings/hhs-jennings-county/_docs/personalize-your-plate-tip-sheet_filipino_nnm22_english1.pdf)). They are popular and nutrition guides, not a survey, so treat "how many dishes" as a product decision, not a fact.

## What the app does today

- The planner screen shows **one dish per slot** (breakfast, lunch, dinner). `planFor(day, type)` returns the first matching plan and "Add meal" only appears when the slot is empty (`meal-plan.page.ts:128`, `meal-plan.page.html:43-66`).
- The server has **no unique rule** on date + meal type, so extra rows are possible; the screen just never creates them.
- Each slot also gets an automatic **side dish** ("With Steamed Pechay", `SecondaryDishPlanner`) the user cannot choose, and an optional **carb side** (rice type).
- The weekly generator makes one main dish per slot. Saving a batch with `replace_conflicting` **deletes every scheduled plan in the same date + slot** (`MealPlanBatchController::conflictsFor`, line 502, deleted at line 327). With extra dishes this would silently delete the extras.
- Everything else is per plan and already works for several: readiness, ingredient check, cook mode, history (`meal_history.meal_plan_id` is unique per plan, not per slot), shopping shortages, and the diner overlap check.

## Recommended design: several plan rows per slot

Keep one `meal_plans` row per dish and add an order, instead of a new table.

| Choice | Why |
|---|---|
| Add `dish_order` (1 = main) to `meal_plans` | Smallest change. Every existing feature keeps working per dish. A new table would mean rewriting cooking, history and shopping. |
| Main dish keeps the carb side and the auto side dish; extra dishes have neither | Rice is served once per meal, not per ulam. |
| Extra dishes share the main dish's diners and servings by default, editable | Matches how a family eats from shared dishes. |
| Limit of 4 dishes per slot (a constant) | Keeps screens and shopping manageable. |
| The auto side dish becomes a **suggestion chip** ("Add Steamed Pechay") | Keeps Josh's idea, gives the choice back. |

## Phases

### Phase 1: add and see several dishes (about 1 day)
- Migration: `dish_order` (default 1), index on user/family + date + meal type.
- API: `POST /meal-plans` accepts an existing slot and assigns the next `dish_order`; refuse the 5th. Safety (allergy, diet, child, diabetic warning) runs per dish exactly as today.
- Planner screen: slot shows a list of dishes with "Add another dish" under the last one; delete and edit work per dish; the readiness chip shows the worst status of the slot.
- Tests: add a second and third dish, limit, delete the main dish (renumber), every safety rule on an extra dish.

### Phase 2: stay correct everywhere else (about half a day)
- **Weekly generator:** replacing a conflicting slot deletes only the **main** dish unless the user chooses "replace everything in that slot"; the confirmation says how many extra dishes would go.
- **Diner overlap check:** keep it per slot (a diner can eat several dishes at one meal, but not a personal plan and a household plan at once).
- **Shopping and readiness:** shortages from all dishes in the slot add together (the aggregator already merges by ingredient); "Meal readiness" and the home screen count the slot once.
- **History and cook now:** cooking a dish records one history row per dish; Recipes-tab "Cook now" stays a single dish.

### Phase 3: cook the whole meal together (about half a day, optional)
- Cook mode for a slot: one combined ingredient checklist and "Start all", steps shown per dish with a tab or accordion. Without this, each dish is cooked from its own page, which works but is clumsier.
- Combined pantry deduction in one confirmation.

### Phase 4: polish (a few hours)
- Suggestion chips for a side dish and a gulay that fit the main (reuse `SecondaryDishPlanner`).
- "Copy this meal to another day" copies all its dishes.

## Portion balance: not too much, not too little (added after your feedback)

**Decided:** 4 dishes per slot. **Requirement:** suggestions and cooked amounts follow how many people eat and their portions, so a meal with 3 ulam does not make 3 full batches.

### What the app already knows
- Each planned meal has `diner_profile_ids` and **`serving_equivalents`**: the number of adult portions after children's smaller portions (`ChildMealPlanner`). That number is the base for everything below. Shopping, ingredient checks and cooking already scale from it.

### The idea: every dish gets a share of the meal
Instead of "servings for each dish = number of people", each dish gets a **share** of the meal and servings are `people-equivalents x share`.

| Dish kind (from the recipe's tags and ingredients) | Share when it is the only dish | With 2 dishes | With 3 dishes | With 4 dishes |
|---|---|---|---|---|
| Ulam (meat, fish, egg, tofu) | 1.0 | 0.65 each | 0.5 each | 0.4 each |
| Gulay (vegetable dish) | 0.75 | 0.5 | 0.4 | 0.35 |
| Sabaw (soup) | 0.75 | 0.5 | 0.4 | 0.35 |

- **These numbers are my starting assumption, not official data.** I could not find an official gram table per meal. The plate guide (Pinggang Pinoy) only gives proportions: roughly half vegetables and fruit, a quarter to a third rice, a sixth to a quarter protein ([GMA](https://www.gmanetwork.com/news/topstories/nation/967576/doh-urges-pinoys-eat-in-moderation-follow-food-portioning-guide-during-holidays/story), [Rappler](https://www.rappler.com/?p=62419), [PEP](https://www.pep.ph/lifestyle/food/rice-pinggang-pinoy-a717-20250712)). So the shares must be shown as approximate and editable, and kept in one config file so they can be tuned later by someone who knows (for example a nutritionist).
- **Rice** keeps its own rule (the carb side logic already handles it per person), not a share.
- **Worked example:** 5 people (4 adults + 1 child = 4.5 equivalents), main ulam + a gulay + a sabaw. Servings to cook: ulam 4.5 x 0.5 = 2.3, gulay 4.5 x 0.4 = 1.8, sabaw 4.5 x 0.4 = 1.8. The shopping list and the pantry check use those amounts, not 4.5 for each.

### What the person sees
- On each dish card: "Cook about 2 servings (for 4.5 portions of a 3-dish meal)" and a plus/minus control to change it. A changed amount is remembered and the app says it is custom.
- A **meal balance line** under the slot: "Enough for 5 people" (green), "A little light, add a dish or more servings" (amber) or "More than needed, this may leave leftovers" (amber). The line compares the sum of all shares with the number of people, with a tolerance (for example 0.8 to 1.3 of the target) so it is not nagging.
- When people or servings change (a diner added or removed, a child's portion mode changed), every dish in the slot is **rescaled together**, unless that dish has a custom amount.

### Suggestions that balance the meal
- "Add a dish" suggests what is **missing**: if the meal has an ulam and no gulay, suggest a gulay; if it has two ulam, suggest a gulay or sabaw rather than a third ulam.
- Suggestions are safe for the people eating (the same allergy, diet, child and low-sugar rules as today) and prefer dishes that use what is in the pantry or expiring, and that do not repeat the main ingredient or cooking method (reuse `SecondaryDishPlanner`).
- Each suggestion states the servings it would be cooked at, so the person sees the amount before adding it.
- A diabetic diner in the meal keeps the existing rice and sugar guidance; the share rules never raise their carb portion.

### Where this goes in the phases
- Phase 1 stores each dish's `servings` as today and adds `portion_share` (default from the table) and `servings_custom` (true when edited).
- **Phase 2b (about 1 day, new):** the share table in config, rescaling when people change, the balance line, and tests (a meal with 1, 2 and 4 dishes; a child portion; a custom amount survives a rescale; the totals never fall below one serving).
- Phase 4 suggestions use the "what is missing" rule above.

## Risks

- **Silent deletes** in the generator (covered in Phase 2, needs its own test).
- **Totals:** the health score and nutrition view are per dish today; a meal-level total would need a new calculation, so keep it out of scope or label it "per dish".
- **Old data:** existing plans get `dish_order = 1`, so nothing changes for them.
- **Screen space:** a slot with four dishes needs a compact card on small phones.

## Decisions and open questions

Decided: **4 dishes per slot**, and portions/suggestions must follow the number of people and their servings (see the section above).

1. Weekly generator: keep **one** ulam per meal and let people add more, or offer a "2 ulam" option?
2. Is the automatic side dish better as a **chip they tap**, or should it also stay automatic?
3. The share table above (ulam 1.0, 0.65, 0.5, 0.4 and so on): is this a reasonable start, or do you know someone who can review it?
4. Phase 3 (cook the whole meal together) now, or after Phases 1 and 2 are tested?

Total estimate with the portion work: about **3 to 3.5 days** (Phase 1: 1 day, Phase 2: half a day, Phase 2b: 1 day, Phase 3: half a day, Phase 4: a few hours).
