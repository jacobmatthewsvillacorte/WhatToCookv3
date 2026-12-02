# Proposal: who can see allergies and health conditions (not built, for your decision)

Written 2026-12-02. Nothing in this document has been implemented.

## How it works today

- Every household profile has five fields that can be private: health conditions, allergies, dietary restrictions, likes, dislikes. Each has its own switch in `visible_to_family`, and **all five default to hidden**.
- Who sees what (`HouseholdProfileController::forViewer`): the household **owner** and the **profile's own member** see everything. Every other member sees only the fields switched on.
- **Safety ignores privacy.** Meal planning, recipe filtering, swap suggestions and the "this recipe has X" refusal all use hidden allergies and diets, so a hidden allergy still protects the person. Likes and dislikes only re-rank, and they respect the switches (fixed in task 1.1).
- A user also has a personal `Profile` (separate from any household profile). It is used for personal meals only. Nothing copies between the two.

## Problems this causes

1. **Silent refusals.** Another member, or a guest cook who is not the owner, gets "This recipe has shrimp, which a diner here avoids" with no way to know who. They may cook the dish outside the app, or think the app is broken.
2. **No middle option.** The choice is "everyone sees the allergy and the name" or "nobody sees anything". For a food allergy the useful fact for the person cooking is "someone avoids shellfish", not who or why.
3. **Several households.** A person in two households has two household profiles plus a personal one. Editing an allergy in one place does not update the others, so a new allergy can be missing from a household they cook in.
4. **Children.** A child's profile is managed by the owner, so the privacy switch protects the child from other adults only in name.

## Options

| | What changes | Good | Bad |
|---|---|---|---|
| **A. Leave it** | Nothing | No work, no new privacy risk | Problems 1 to 4 stay |
| **B. Three levels for allergies and diets (recommended)** | Per profile, allergies and diets get: **Hidden** (today's default), **Shown without a name** ("Someone avoids shellfish"), **Shown with the name** | Cooks see what to avoid without learning who; hidden still works for those who want it | One more setting to explain; a small database change |
| **C. Always show allergies without a name** | Remove the option to hide the allergy itself | Simplest and safest for cooking | Takes a choice away from users; some will object |

## Recommendation: B, with these details

- **Allergies and dietary restrictions** get the three levels. Default: **shown without a name** for allergies (safety first), hidden for health conditions (unchanged), likes and dislikes unchanged.
- **Anonymous list on meal pages:** meal details, cook mode and recipe pages show a line such as "Avoided at this table: shellfish, peanut". It lists only the diners in that meal, never names, unless the profile chose "with the name".
- **Refusals** say "a diner at this meal avoids shellfish" for anonymous profiles, and name the person only for "with the name" profiles or for the owner.
- **Health conditions stay private** (diabetes is a health condition, not an allergy). The diabetic warning only tells the person it concerns, or the owner.
- **Several households:** when a member adds or changes an allergy in their personal profile, ask once "Apply this to your profiles in your other households?" Never copy silently.
- **Children:** the owner chooses the level for a child's profile, and the child's profile shows who made the choice.

## What would be built (about 2 days)

1. Migration: `allergy_visibility` (`hidden`, `anonymous`, `named`) on household profiles and personal profiles, mapping today's `true` to `named` and `false` to `anonymous` for allergies only after you confirm that default.
2. `HouseholdProfileController::forViewer` returns an anonymous summary for `anonymous` profiles.
3. A small service that builds "avoided at this table" for a meal from its diners.
4. Screens: the line above on meal details, cook mode and recipe detail; the three-way setting on the profile form; the "apply to my other households" prompt.
5. Tests for every level and for owner, member and outsider viewers, including a check that nothing reveals a name or condition by accident.

## Questions for you

1. Is "shown without a name" an acceptable default for allergies, or should the default stay hidden?
2. Should the owner always see names, as today?
3. Do you want the "apply to my other households" prompt, or keep each household separate?
