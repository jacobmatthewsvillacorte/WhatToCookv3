/** "2", "0.5", "1/2", "1 1/2" → number; anything else (e.g. "a pinch") → undefined. */
export function parseQuantity(value?: string | number | null): number | undefined {
  if (value === null || value === undefined) return undefined;
  const text = String(value).trim();
  if (text === '') return undefined;
  const mixed = /^(\d+(?:\.\d+)?)\s+(\d+)\s*\/\s*(\d+)$/.exec(text);
  if (mixed) return Number(mixed[1]) + Number(mixed[2]) / Number(mixed[3]);
  const fraction = /^(\d+(?:\.\d+)?)\s*\/\s*(\d+(?:\.\d+)?)$/.exec(text);
  if (fraction) return Number(fraction[2]) ? Number(fraction[1]) / Number(fraction[2]) : undefined;
  return /^\d+(?:\.\d+)?$/.test(text) ? Number(text) : undefined;
}

const FRACTIONS: Array<[number, string]> = [[0.25, '1/4'], [1 / 3, '1/3'], [0.5, '1/2'], [2 / 3, '2/3'], [0.75, '3/4']];

/** Kitchen-friendly display: 1.5 → "1 1/2", 0.33 → "1/3", 2.4 → "2.4". */
export function formatQuantity(value: number): string {
  const whole = Math.floor(value);
  const rest = value - whole;
  if (rest < 0.02) return String(whole);
  const match = FRACTIONS.find(([amount]) => Math.abs(rest - amount) < 0.02);
  if (match) return whole ? `${whole} ${match[1]}` : match[1];
  return String(Math.round(value * 100) / 100);
}

/** Scale a recipe quantity; text quantities ("to taste") are returned unchanged. */
export function scaleQuantity(quantity: string | undefined, factor: number): string {
  const amount = parseQuantity(quantity);
  return amount === undefined ? quantity || '' : formatQuantity(amount * factor);
}
