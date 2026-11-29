import { describe, expect, it } from 'vitest';
import { formatDate, formatMoment } from './date';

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
});
