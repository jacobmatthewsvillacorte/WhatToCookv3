/** Where the "Go to…" search can take you. Words in `keywords` are what people might type instead of the page's name. */
export interface Destination {
  id: string;
  title: string;
  description: string;
  path: string;
  icon: string;
  keywords: string[];
}

export const DESTINATIONS: Destination[] = [
  { id: 'dashboard', title: 'Home', description: 'Meal ideas for tonight', path: '/tabs/dashboard', icon: 'home-outline', keywords: ['dashboard', 'suggestions', 'tonight', 'craving', 'main'] },
  { id: 'pantry', title: 'Pantry', description: 'Your ingredients and expiry dates', path: '/tabs/pantry', icon: 'basket-outline', keywords: ['ingredients', 'inventory', 'stock', 'expiry', 'expire', 'fresh', 'receipt', 'voice', 'scan'] },
  { id: 'recipes', title: 'Recipes', description: 'Find and cook a recipe', path: '/tabs/recipes', icon: 'restaurant-outline', keywords: ['recipe', 'cook', 'dish', 'food', 'menu', 'search'] },
  { id: 'meal-plan', title: 'Weekly meal planner', description: 'Plan your week', path: '/tabs/meal-plan', icon: 'calendar-outline', keywords: ['plan', 'planner', 'week', 'calendar', 'schedule', 'meals', 'breakfast', 'lunch', 'dinner'] },
  { id: 'shopping-list', title: 'Shopping list', description: 'What to buy', path: '/shopping-list', icon: 'cart-outline', keywords: ['grocery', 'groceries', 'buy', 'missing', 'market', 'list', 'pdf', 'export'] },
  { id: 'favorites', title: 'Favorites', description: 'Recipes you saved', path: '/favorites', icon: 'heart-outline', keywords: ['favourites', 'favourite', 'saved', 'liked', 'bookmark'] },
  { id: 'profile', title: 'Profile', description: 'Allergies, diet and health', path: '/profile', icon: 'person-outline', keywords: ['account', 'allergy', 'allergies', 'diet', 'health', 'conditions', 'likes', 'dislikes', 'preferences', 'me'] },
  { id: 'settings', title: 'Settings', description: 'Dark mode and app options', path: '/settings', icon: 'settings-outline', keywords: ['dark', 'light', 'theme', 'mode', 'appearance', 'options', 'logout', 'sign out'] },
  { id: 'family', title: 'Family & members', description: 'Household and invitations', path: '/family', icon: 'people-outline', keywords: ['household', 'members', 'invite', 'join', 'code', 'group'] },
  { id: 'meal-history', title: 'Meal history', description: 'What you cooked before', path: '/meal-history', icon: 'time-outline', keywords: ['history', 'past', 'cooked', 'previous', 'log'] },
];

const normalise = (text: string) => text.toLowerCase().replace(/[^a-z0-9 ]+/g, ' ').replace(/\s+/g, ' ').trim();

/**
 * Pages that match what the person typed, best first. Empty text lists every page (so it also works as a menu).
 * Every word typed must match the start of a word in the title or in a keyword ("shop" finds Shopping list,
 * "dark mo" finds Settings). Title matches rank above keyword matches.
 */
export function filterDestinations(query: string, destinations: Destination[] = DESTINATIONS): Destination[] {
  const words = normalise(query).split(' ').filter(Boolean);
  if (!words.length) return destinations;
  const scored = destinations.map((destination, index) => {
    const title = normalise(destination.title).split(' ');
    const keywords = destination.keywords.reduce<string[]>((all, keyword) => all.concat(normalise(keyword).split(' ')), []);
    let score = 0;
    for (const word of words) {
      if (title.some(part => part.startsWith(word))) score += 3;
      else if (normalise(destination.title).includes(word)) score += 2;
      else if (keywords.some(part => part.startsWith(word))) score += 1;
      else return { destination, score: 0, index };       // one word matched nothing: not a match
    }
    return { destination, score, index };
  });
  return scored.filter(entry => entry.score > 0).sort((a, b) => b.score - a.score || a.index - b.index).map(entry => entry.destination);
}
