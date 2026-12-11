import { afterEach, describe, expect, it, vi } from 'vitest';
import { formatDate, formatMoment, thisMonth } from './date';

describe('dates', () => {
  it('shows 2026-03-01 as 01/03/2026 and a UTC moment in Asia/Hebron', () => {
    expect(formatDate('2026-03-01')).toBe('01/03/2026');
    // Winter, UTC+2: the moment crosses midnight into the next day.
    expect(formatMoment('2026-01-15T22:30:00Z')).toBe('16/01/2026 00:30');
    // Summer, UTC+3, in Laravel's own format with microseconds.
    expect(formatMoment('2026-07-01T10:00:00.000000Z')).toBe('01/07/2026 13:00');
  });

  it('refuses a date or a moment it cannot read', () => {
    expect(() => formatDate('01/03/2026')).toThrow();
    expect(() => formatMoment('not a moment')).toThrow();
    // Without the Z it would be read in the browser's own zone.
    expect(() => formatMoment('2026-07-01 10:00:00')).toThrow();
  });

  describe('thisMonth', () => {
    afterEach(() => vi.useRealTimers());

    it('gives the first and last day of the month that holds today in the company\'s time zone', () => {
      vi.useFakeTimers({ toFake: ['Date'] });
      // 22:30 UTC on 29 February is already 1 March in Hebron.
      vi.setSystemTime(new Date('2028-02-29T22:30:00Z'));
      expect(thisMonth('Asia/Hebron')).toEqual({ from: '2028-03-01', to: '2028-03-31' });
      expect(thisMonth('UTC')).toEqual({ from: '2028-02-01', to: '2028-02-29' });
      vi.setSystemTime(new Date('2026-12-15T10:00:00Z'));
      expect(thisMonth('Asia/Hebron')).toEqual({ from: '2026-12-01', to: '2026-12-31' });
    });
  });
});
