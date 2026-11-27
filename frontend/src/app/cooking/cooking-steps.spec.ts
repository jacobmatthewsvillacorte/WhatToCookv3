import { clockLabel, parseSteps, stepTimers } from './cooking-steps';

describe('cooking steps', () => {
  it('splits lines and drops the author numbering', () => {
    expect(parseSteps('1. Saute garlic.\n\n2) Add chicken\nStep 3: Simmer\n  Serve hot  ')).toEqual(['Saute garlic.', 'Add chicken', 'Simmer', 'Serve hot']);
    expect(parseSteps(null)).toEqual([]);
  });

  it('keeps numbers that are part of the step', () => {
    expect(parseSteps('2 cups water go in first')).toEqual(['2 cups water go in first']);
    expect(parseSteps('1.5 cups rice, rinsed')).toEqual(['1.5 cups rice, rinsed']);
  });

  it('finds timers, using the upper end of a range', () => {
    expect(stepTimers('Simmer 15-20 minutes until tender.')).toEqual([20]);
    expect(stepTimers('Boil for 1 hour, then rest 10 mins.')).toEqual([60, 10]);
    expect(stepTimers('Bake 25 to 30 min')).toEqual([30]);
    expect(stepTimers('Add 2 cups of water')).toEqual([]);
    expect(stepTimers(undefined)).toEqual([]);
  });

  it('reads fractions and combined durations correctly (no 2-hour timer for "1 1/2 hours")', () => {
    expect(stepTimers('Simmer 1 1/2 hours.')).toEqual([90]);
    expect(stepTimers('Braise for 1/2 hour')).toEqual([30]);
    expect(stepTimers('Bake 1½ hours')).toEqual([90]);
    expect(stepTimers('Cook 1 hour 30 minutes, stirring')).toEqual([90]);
    expect(stepTimers('Let it rest for a 10-minute break')).toEqual([10]);
  });

  it('drops "Step 2" numbering without punctuation', () => {
    expect(parseSteps('Step 2 Heat the oil')).toEqual(['Heat the oil']);
    expect(parseSteps('10 - 15 minutes simmer')).toEqual(['10 - 15 minutes simmer']); // a range, not numbering
  });

  it('formats a countdown clock', () => {
    expect(clockLabel(0)).toBe('0:00');
    expect(clockLabel(65)).toBe('1:05');
    expect(clockLabel(-3)).toBe('0:00');
  });
});
