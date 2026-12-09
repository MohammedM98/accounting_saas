import { describe, expect, it } from 'vitest';
import { westernDigits } from './digits';

// Finding 11 of docs/review/audit-pk00-pk04/report.md: one conversion for every field that reads digits
// (MoneyInput, DateInput, the rate and places of S2-03, the two-factor code).
describe('westernDigits', () => {
  it('turns Arabic-Indic digits, and the Persian forms an Arabic keyboard may give, into 0–9', () => {
    expect(westernDigits('٠١٢٣٤٥٦٧٨٩')).toBe('0123456789');
    expect(westernDigits('۰۱۲۳۴۵۶۷۸۹')).toBe('0123456789');
  });

  it('leaves everything else as it was typed', () => {
    expect(westernDigits('٣٫٦٥')).toBe('3٫65');
    expect(westernDigits('12 ٣٤-ab ١,٢')).toBe('12 34-ab 1,2');
    expect(westernDigits('')).toBe('');
  });
});
