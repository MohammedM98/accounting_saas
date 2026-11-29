/**
 * An amount from the API: a decimal string with four places, "1234.5000" (C2). Written `string & {}`
 * so TypeScript keeps the name and the lint can refuse any arithmetic on it (R-09).
 */
export type Money = string & {};

const DECIMAL = /^-?\d+(\.\d+)?$/;
const formats = new Map<number, Intl.NumberFormat>();

/**
 * Shows an amount with its currency's decimal places. `Intl.NumberFormat` is given the string itself,
 * so every digit is kept and the last one is rounded half away from zero; nothing is calculated.
 */
export function formatMoney(amount: Money, decimalPlaces: number): string {
  if (!DECIMAL.test(amount)) throw new Error(`Not an amount: "${amount}"`);
  let format = formats.get(decimalPlaces);
  if (!format) {
    format = new Intl.NumberFormat('en-US', {
      minimumFractionDigits: decimalPlaces,
      maximumFractionDigits: decimalPlaces,
      signDisplay: 'negative',
    });
    formats.set(decimalPlaces, format);
  }
  return format.format(amount as Intl.StringNumericLiteral);
}
