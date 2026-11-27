/**
 * Turn stored instructions into clean steps and find timers written in them.
 * Kept pure so the cooking page stays small and these rules are unit-tested.
 */

/** One step per non-empty line, without the author's own numbering ("1.", "Step 2:", "Step 3", "4)"). */
export function parseSteps(instructions?: string | null): string[] {
  return (instructions || '')
    .split(/\r?\n/)
    // Numbering must be followed by a space, so "1.5 cups rice" keeps its quantity.
    .map(line => line.trim().replace(/^(?:step\s*\d+\s*[.):\-]?|\d+\s*[.):\-])(?=\s)(?!\s*\d)\s*/i, '').trim())
    .filter(Boolean);
}

const VULGAR: Record<string, number> = { '½': 0.5, '¼': 0.25, '¾': 0.75, '⅓': 1 / 3, '⅔': 2 / 3 };
/** A quantity: "20", "1.5", "1 1/2", "1/2", "½", "1½". Not preceded by a digit or "/". */
const QTY = String.raw`(?<![\d/.])(?:\d+(?:\.\d+)?(?:\s+\d+\/\d+|\s*[½¼¾⅓⅔])?|\d+\/\d+|[½¼¾⅓⅔])`;
const HOURS = String.raw`(?:hours?|hrs?)`;
const MINUTES = String.raw`(?:minutes?|mins?)`;

function quantity(text: string): number {
  const t = text.trim();
  const vulgar = Object.keys(VULGAR).find(symbol => t.endsWith(symbol));
  if (vulgar) return (Number(t.slice(0, -1).trim()) || 0) + VULGAR[vulgar];
  const mixed = /^(\d+(?:\.\d+)?)\s+(\d+)\/(\d+)$/.exec(t);
  if (mixed) return Number(mixed[1]) + Number(mixed[2]) / Number(mixed[3]);
  const fraction = /^(\d+)\/(\d+)$/.exec(t);
  if (fraction) return Number(fraction[2]) ? Number(fraction[1]) / Number(fraction[2]) : 0;
  return Number(t);
}

/**
 * Minutes mentioned in a step: "Simmer 15-20 minutes" → [20], "boil 1 1/2 hours" → [90],
 * "1 hour 30 minutes" → [90], "a 10-minute rest" → [10], "rest 5 mins, then bake 30 min" → [5, 30].
 * Ranges use the upper bound so food isn't undercooked.
 */
export function stepTimers(step?: string | null): number[] {
  if (!step) return [];
  const found: number[] = [];
  const add = (minutes: number) => {
    const rounded = Math.round(minutes);
    if (rounded > 0 && rounded <= 240 && !found.includes(rounded)) found.push(rounded);
  };
  // "1 hour 30 minutes" / "1 hr and 15 mins" is one duration, not two timers.
  const rest = step.replace(new RegExp(String.raw`(${QTY})\s*-?\s*${HOURS}\s*(?:and\s+)?(${QTY})\s*-?\s*${MINUTES}\b`, 'gi'), (whole, h, m) => {
    add(quantity(h) * 60 + quantity(m));
    return ' '.repeat(whole.length);
  });
  const single = new RegExp(String.raw`(${QTY})(?:\s*(?:-|–|to)\s*(${QTY}))?\s*-?\s*(${HOURS}|${MINUTES})\b`, 'gi');
  let match: RegExpExecArray | null;
  while ((match = single.exec(rest)) !== null) {
    const amount = quantity(match[2] ?? match[1]);
    add(/^h/i.test(match[3]) ? amount * 60 : amount);
  }
  return found;
}

/** "m:ss" for a number of seconds. */
export function clockLabel(totalSeconds: number): string {
  const seconds = Math.max(0, Math.round(totalSeconds));
  return `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
}
