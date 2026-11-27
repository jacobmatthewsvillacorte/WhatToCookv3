import { localDateString, parseLocalDate } from './dates';

describe('local dates', () => {
  it('formats the LOCAL calendar date, not the UTC one', () => {
    // 07:30 local on 28 Nov: in UTC+8 toISOString() would still say 27 Nov.
    const earlyMorning = new Date(2026, 10, 28, 7, 30);
    expect(localDateString(earlyMorning)).toBe('2026-11-28');
    expect(localDateString(new Date(2026, 0, 5, 23, 59))).toBe('2026-01-05');
  });

  it('parses YYYY-MM-DD as local midnight', () => {
    const date = parseLocalDate('2026-12-01');
    expect([date.getFullYear(), date.getMonth(), date.getDate(), date.getHours()]).toEqual([2026, 11, 1, 0]);
    expect(parseLocalDate('2026-12-01T00:00:00.000000Z').getDate()).toBe(1);
  });
});
