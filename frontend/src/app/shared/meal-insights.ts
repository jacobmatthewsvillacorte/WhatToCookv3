import { HealthScore, MealTag, Recommendation } from '../services/api.models';

/**
 * "What are you craving?" options. Tag cravings filter on tags the backend
 * computed (app/Services/MealInsights.php); the app never re-derives the rules.
 */
export type Craving = 'for_you' | 'healthiest' | 'almost' | MealTag;

export interface CravingOption { key: Craving; label: string; icon: string; }

export const CRAVINGS: CravingOption[] = [
  { key: 'for_you', label: 'For you', icon: 'sparkles-outline' },
  { key: 'healthiest', label: 'Healthiest', icon: 'leaf-outline' },
  { key: 'use_it_up', label: 'Use it up', icon: 'hourglass-outline' },
  // SuperCook-style: missing only 1-2 ingredients, one small shopping trip away.
  { key: 'almost', label: 'Almost there', icon: 'cart-outline' },
  { key: 'quick', label: 'Quick', icon: 'flash-outline' },
  { key: 'light', label: 'Something light', icon: 'sunny-outline' },
  // Labels say exactly what the rule checks: ≤30 g carbs + no sugary ingredient; not spicy/raw/hard.
  { key: 'low_sugar', label: 'Lower carb', icon: 'water-outline' },
  { key: 'kid_friendly', label: 'Mild', icon: 'happy-outline' },
  { key: 'comfort', label: 'Comfort food', icon: 'cafe-outline' },
];

/** Shown when a craving has no matching recipe. */
export const CRAVING_EMPTY: Record<Craving, string> = {
  for_you: 'No meal ideas yet. Add recipes and pantry items to get suggestions.',
  healthiest: 'No recipes match yet. Add recipes to get suggestions.',
  use_it_up: 'No recipe uses an item from this pantry that expires in the next 3 days.',
  almost: 'No recipe is just 1 or 2 ingredients away right now.',
  quick: 'No recipes take 30 minutes or less yet.',
  light: 'No lighter recipes (350 kcal or less per serving) yet.',
  low_sugar: 'No lower-carb recipes (30 g or less per serving, no added sugar) match yet.',
  kid_friendly: 'No mild recipes (not spicy, not raw) match yet.',
  comfort: 'No soups or stews match yet.',
};

const healthPoints = (item: Recommendation): number => item.health?.score ?? 50;

/**
 * "For you" balances what you can cook now with how healthy it is: half pantry match,
 * half health score. A dish you have everything for still wins over a slightly
 * healthier one you would need to shop for, but the healthiest options rise.
 */
export function forYouScore(item: Recommendation): number {
  // Likes lift and dislikes sink a recipe (same weights as the server's ranking, halved like the rest of this sum).
  const taste = item.preference ? Math.min(3, item.preference.liked_count) * 2.5 - Math.min(3, item.preference.disliked_count) * 7.5 : 0;
  return item.match_percentage * 0.5 + healthPoints(item) * 0.5 + taste;
}

export function applyCraving(items: Recommendation[], craving: Craving): Recommendation[] {
  const pool = craving === 'for_you' || craving === 'healthiest'
    ? [...items]
    : craving === 'almost'
      ? items.filter(isAlmostThere)
      : items.filter(item => item.tags?.includes(craving));
  const score = craving === 'healthiest' ? healthPoints : forYouScore;
  // Stable tie-break by name so the list does not jump between refreshes.
  return pool.sort((a, b) => score(b) - score(a) || a.recipe.name.localeCompare(b.recipe.name));
}

/** Missing only 1 or 2 ingredients (a staple or a review item doesn't count as missing). */
export function isAlmostThere(item: Recommendation): boolean {
  const missing = item.missing_ingredients.length;
  return missing >= 1 && missing <= 2;
}

export function gradeLabel(grade: HealthScore['grade']): string {
  // Modest wording: the grade rests on four nutrition heuristics, not a dietitian's assessment.
  return { A: 'Healthier choice', B: 'Good choice', C: 'Balanced', D: 'Enjoy sometimes', E: 'Occasional treat' }[grade];
}

/** "Uses 4 of 6 from your pantry" instead of a bare (and discouraging) "0% match". */
export function pantryLine(item: Recommendation): string {
  const total = item.available_ingredients.length + (item.needs_review_ingredients?.length || 0) + item.missing_ingredients.length;
  const have = item.available_ingredients.length;
  if (!total) return '';
  if (have === total) return 'You have everything';
  if (have === 0) return `Shop for ${total} ingredient${total === 1 ? '' : 's'}`;
  return `You have ${have} of ${total} ingredients`;
}

export interface TasteNote { text: string; icon: string; tone: 'like' | 'dislike'; }

/**
 * The one-line reason on a card when it matches a like or a dislike. A dislike wins when both apply,
 * because that is the one worth warning about. Household cards carry counts only (food names stay private).
 */
export function tasteNote(preference?: { liked: string[]; disliked: string[]; liked_count: number; disliked_count: number } | null): TasteNote | null {
  if (!preference) return null;
  if (preference.disliked_count > 0) {
    return { tone: 'dislike', icon: 'thumbs-down-outline', text: preference.disliked.length ? 'Has ' + preference.disliked.slice(0, 2).join(' and ') + ', which you dislike' : 'Has ' + (preference.disliked_count > 1 ? 'foods' : 'a food') + ' someone here dislikes' };
  }
  if (preference.liked_count > 0) {
    return { tone: 'like', icon: 'thumbs-up-outline', text: preference.liked.length ? 'You like ' + preference.liked.slice(0, 2).join(' and ') : 'Has ' + (preference.liked_count > 1 ? 'foods' : 'a food') + ' someone here likes' };
  }
  return null;
}
