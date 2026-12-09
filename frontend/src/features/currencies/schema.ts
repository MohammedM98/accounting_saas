import type { TFunction } from 'i18next';
import { z } from 'zod';

// The fields of S2-03 part 2, as the form sends them; the server's rules are its own (a code of three
// capital letters free in the company, places 0–4, a rate above zero with up to eight decimals, one
// rate per date) and its 422 answers them beside the field (ui-prompts 1.4). The rate stays the
// string typed, in Western digits (conventions C2).

/** Arabic-Indic digits and the Arabic decimal point, as an Arabic keyboard types them, in Western form. */
const western = (typed: string) =>
  typed
    .replace(/[٠-٩۰-۹]/g, (digit) => String(digit.charCodeAt(0) & 0xf))
    .replace(/٫/g, '.')
    .replace(/\s/g, '');

/** The three names, all an edit sends (the code and places are set at creation only, screens S2 point 5). */
export function currencyNamesSchema(t: TFunction) {
  const text = (max: number, required: string, long: string) => z.string().trim().min(1, t(required)).max(max, t(long));
  return z.object({
    name_ar: text(50, 'currencies.form.nameArRequired', 'currencies.form.nameLong'),
    name_en: text(50, 'currencies.form.nameEnRequired', 'currencies.form.nameLong'),
    symbol: text(10, 'currencies.form.symbolRequired', 'currencies.form.symbolLong'),
  });
}

/** A new currency's five fields; the places are typed as text and sent as the number the API takes. */
export function currencySchema(t: TFunction) {
  return currencyNamesSchema(t).extend({
    code: z.string().trim().toUpperCase().min(1, t('currencies.form.codeRequired')),
    decimal_places: z.string().transform(western).pipe(z.string().min(1, t('currencies.form.placesRequired'))).pipe(z.coerce.number<string>()),
  });
}

export type CurrencyForm = z.input<ReturnType<typeof currencySchema>>;
export type CurrencyValues = z.output<ReturnType<typeof currencySchema>>;
export type CurrencyNames = z.output<ReturnType<typeof currencyNamesSchema>>;

export function rateSchema(t: TFunction) {
  return z.object({
    rate_date: z.string().min(1, t('currencies.rate.dateRequired')),
    rate: z.string().transform(western).pipe(z.string().min(1, t('currencies.rate.rateRequired'))),
  });
}

export type RateForm = z.input<ReturnType<typeof rateSchema>>;
export type RateValues = z.output<ReturnType<typeof rateSchema>>;
