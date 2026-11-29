import { describe, expect, it } from 'vitest';
import { formatMoney } from './money';

describe('formatMoney', () => {
  it('shows 1250.0000 ILS as 1,250.00 and 1.0005 JOD as 1.001 without arithmetic', () => {
    expect(formatMoney('1250.0000', 2)).toBe('1,250.00');
    expect(formatMoney('1.0005', 3)).toBe('1.001');
    // Beyond a double's precision: only a string-based format keeps every digit.
    expect(formatMoney('123456789012345.6789', 4)).toBe('123,456,789,012,345.6789');
    expect(formatMoney('9007199254740993.0000', 2)).toBe('9,007,199,254,740,993.00');
  });

  it('rounds half away from zero, with a leading minus, and zero as 0.00', () => {
    expect(formatMoney('-1.0005', 3)).toBe('-1.001');
    expect(formatMoney('-30.2500', 2)).toBe('-30.25');
    expect(formatMoney('0.0000', 2)).toBe('0.00');
    expect(formatMoney('-0.0040', 2)).toBe('0.00');
  });

  it('refuses a value that is not a decimal string', () => {
    expect(() => formatMoney('abc', 2)).toThrow();
    expect(() => formatMoney('1e3', 2)).toThrow();
    expect(() => formatMoney('', 2)).toThrow();
  });
});
