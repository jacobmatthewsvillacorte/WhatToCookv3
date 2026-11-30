import { DESTINATIONS, filterDestinations } from './quick-nav';

describe('filterDestinations', () => {
  const ids = (query: string) => filterDestinations(query).map(destination => destination.id);

  it('lists every page when nothing is typed, so it works as a menu too', () => {
    expect(ids('')).toEqual(DESTINATIONS.map(destination => destination.id));
    expect(ids('   ')).toEqual(DESTINATIONS.map(destination => destination.id));
  });

  it('covers every page the project asked for', () => {
    const titles = DESTINATIONS.map(destination => destination.title);
    for (const wanted of ['Home', 'Pantry', 'Recipes', 'Weekly meal planner', 'Shopping list', 'Favorites', 'Profile', 'Settings']) expect(titles).toContain(wanted);
  });

  it('matches the start of a title word, ignoring case', () => {
    expect(ids('shop')).toEqual(['shopping-list']);
    expect(ids('PANT')).toEqual(['pantry']);
    expect(ids('week')[0]).toBe('meal-plan');
  });

  it('finds a page by what the person might call it', () => {
    expect(ids('grocery')).toEqual(['shopping-list']);
    expect(ids('expiry')).toContain('pantry');
    expect(ids('allergies')[0]).toBe('profile');
    expect(ids('dark mode')).toEqual(['settings']);
    expect(ids('saved')).toEqual(['favorites']);
  });

  it('needs every typed word to match, and puts title matches before keyword matches', () => {
    expect(ids('shopping xyz')).toEqual([]);
    expect(ids('meal')[0]).toBe('meal-plan');          // "meal" is in the title of the planner and of Meal history
    expect(ids('plan')[0]).toBe('meal-plan');
  });

  it('returns nothing for text that matches no page', () => {
    expect(ids('unicorn')).toEqual([]);
    expect(ids('!!!')).toEqual(DESTINATIONS.map(destination => destination.id)); // only symbols: treated as empty
  });

  it('sends every page to a real route', () => {
    const paths = DESTINATIONS.map(destination => destination.path);
    expect(new Set(paths).size).toBe(paths.length);
    for (const path of paths) expect(path.startsWith('/')).toBeTrue();
  });
});
