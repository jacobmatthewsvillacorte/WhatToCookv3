import { Recommendation } from '../services/api.models';
import { applyCraving, forYouScore, gradeLabel, pantryLine } from './meal-insights';

const rec = (name: string, match: number, score: number, tags: Recommendation['tags'] = [], have = 0, missing = 0): Recommendation => ({
  recipe: { id: name.length, name }, match_percentage: match,
  available_ingredients: Array.from({ length: have }, () => ({ name: 'x', substitutes: [] })),
  missing_ingredients: Array.from({ length: missing }, () => ({ name: 'y', substitutes: [] })),
  health: { grade: 'C', score, reasons: [] }, tags,
});

describe('meal insights', () => {
  const adobo = rec('Adobo', 100, 23, ['comfort']);
  const chopsuey = rec('Chopsuey', 40, 83, ['quick', 'light']);
  const tinola = rec('Tinola', 70, 80, ['light', 'comfort']);

  it('"For you" balances pantry match and health', () => {
    expect(forYouScore(tinola)).toBe(75);
    expect(applyCraving([adobo, chopsuey, tinola], 'for_you').map(r => r.recipe.name)).toEqual(['Tinola', 'Adobo', 'Chopsuey']);
  });

  it('"Healthiest" sorts by health score only', () => {
    expect(applyCraving([adobo, chopsuey, tinola], 'healthiest').map(r => r.recipe.name)).toEqual(['Chopsuey', 'Tinola', 'Adobo']);
  });

  it('tag cravings filter on backend tags and do not mutate the input', () => {
    const input = [adobo, chopsuey, tinola];
    expect(applyCraving(input, 'light').map(r => r.recipe.name)).toEqual(['Tinola', 'Chopsuey']);
    expect(applyCraving(input, 'kid_friendly')).toEqual([]);
    expect(input[0]).toBe(adobo);
  });

  it('"Almost there" keeps only recipes missing 1 or 2 ingredients', () => {
    const none = rec('Ready', 100, 50, [], 4, 0);
    const one = rec('One short', 80, 60, [], 3, 1);
    const two = rec('Two short', 60, 70, [], 2, 2);
    const three = rec('Three short', 40, 90, [], 1, 3);
    expect(applyCraving([none, one, two, three], 'almost').map(r => r.recipe.name)).toEqual(['One short', 'Two short']);
  });

  it('explains pantry coverage in words', () => {
    expect(pantryLine(rec('a', 0, 0, [], 0, 6))).toBe('Shop for 6 ingredients');
    expect(pantryLine(rec('a', 0, 0, [], 4, 2))).toBe('You have 4 of 6 ingredients');
    expect(pantryLine(rec('a', 0, 0, [], 3, 0))).toBe('You have everything');
  });

  it('labels grades without judgement', () => {
    expect(gradeLabel('A')).toBe('Healthier choice');
    expect(gradeLabel('E')).toBe('Occasional treat');
  });
});
