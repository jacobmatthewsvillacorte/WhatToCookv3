import { formatQuantity, parseQuantity, scaleQuantity } from './quantity';

describe('recipe quantities', () => {
  it('parses whole, decimal, fraction and mixed numbers', () => {
    expect(parseQuantity('2')).toBe(2);
    expect(parseQuantity('0.5')).toBe(0.5);
    expect(parseQuantity('1/2')).toBe(0.5);
    expect(parseQuantity('1 1/2')).toBe(1.5);
    expect(parseQuantity('a pinch')).toBeUndefined();
    expect(parseQuantity('1/0')).toBeUndefined();
    expect(parseQuantity('')).toBeUndefined();
  });

  it('formats like a cook would write it', () => {
    expect(formatQuantity(1.5)).toBe('1 1/2');
    expect(formatQuantity(0.75)).toBe('3/4');
    expect(formatQuantity(1 / 3)).toBe('1/3');
    expect(formatQuantity(4)).toBe('4');
    expect(formatQuantity(2.4)).toBe('2.4');
  });

  it('scales fractions (doubling 1/2 cup gives 1 cup) and leaves text alone', () => {
    expect(scaleQuantity('1/2', 2)).toBe('1');
    expect(scaleQuantity('1 1/2', 2)).toBe('3');
    expect(scaleQuantity('2', 1.25)).toBe('2 1/2');
    expect(scaleQuantity('to taste', 3)).toBe('to taste');
    expect(scaleQuantity(undefined, 3)).toBe('');
  });
});
