/**
 * Calendar dates for the API (YYYY-MM-DD) in the user's LOCAL time zone.
 *
 * Do not use `new Date().toISOString().slice(0, 10)` for "today": toISOString() is UTC, so in
 * the Philippines (UTC+8) it returns yesterday's date before 08:00, and meals or purchases
 * were saved on the wrong day.
 */
export function localDateString(date: Date = new Date()): string {
  const month = String(date.getMonth() + 1).padStart(2, '0');
  const day = String(date.getDate()).padStart(2, '0');
  return `${date.getFullYear()}-${month}-${day}`;
}

/** Parses a YYYY-MM-DD (or ISO datetime) date as LOCAL midnight; `new Date('2026-12-01')` would be UTC midnight. */
export function parseLocalDate(value: string): Date {
  const [year, month, day] = value.slice(0, 10).split('-').map(Number);
  return new Date(year, (month || 1) - 1, day || 1);
}
