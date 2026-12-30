import { useState, type ChangeEvent, type ComponentProps, type FocusEvent } from 'react';
import * as Input from '@/components/ui/input';
import { westernDigits } from '@/lib/digits';
import { formatMoney, type Money } from '@/lib/money';

// MoneyInput (conventions C2 and C6, ui-prompts UI-4, rule R-09): an amount typed as text and given
// back as text. It takes digits, one point, at most four decimals (with `strictPlaces`, at most the
// currency's places) and a leading minus only where the field allows one; anything else is refused and the value stays as it was. On leaving the field it
// shows the currency's places by padding the string. The value never becomes a number. One of the
// 14 shared components.

export type Currency = { code: string; decimal_places: number };

export type MoneyInputProps = Omit<ComponentProps<'input'>, 'value' | 'onChange' | 'size' | 'type' | 'className'> & {
  /** A decimal string, "" when empty. */
  value: Money;
  onChange: (value: Money) => void;
  currency: Currency;
  /** Allows a leading minus (an opening balance, a difference). */
  negative?: boolean;
  /** Takes at most the currency's decimal places instead of four: a document line's amount (decision 95). */
  strictPlaces?: boolean;
  size?: 'medium' | 'small' | 'xsmall';
};

// R-09's form: up to 14 digits, up to four decimals (or the currency's places, when strict).
const amountForm = (negative: boolean, places: number) => new RegExp(`^${negative ? '-?' : ''}\\d{0,14}(\\.\\d{0,${places}})?$`);

/**
 * Arabic-Indic digits to 0–9, the Arabic decimal point to ".", spaces out, and thousands separators
 * out only where they group by three before the point ("1,250.5"); any other comma stays and is refused,
 * so a pasted "1.250,50" is never read as 1.2505.
 */
function normalise(typed: string): string {
  const text = westernDigits(typed)
    .replace(/٫/g, '.')
    .replace(/\s/g, '');
  return /^-?\d{1,3}([,٬]\d{3})+(\.\d*)?$/.test(text) ? text.replace(/[,٬]/g, '') : text;
}

/**
 * The amount written with the currency's places, by string: "1250.5" → "1250.50", the API's
 * "1250.5000" → "1250.50" (only zeros are dropped, never a digit), "007" → "7.00", "-0" → "0.00";
 * "", "-" and "." are no amount.
 */
export function fit(value: string, places: number): string {
  const m = /^(-?)(\d*)(?:\.(\d*))?$/.exec(value);
  if (!m) return value;
  if (!m[2] && !m[3]) return '';
  const whole = m[2]!.replace(/^0+(?=\d)/, '') || '0';
  let fraction = (m[3] ?? '').padEnd(places, '0');
  while (fraction.length > places && fraction.endsWith('0')) fraction = fraction.slice(0, -1);
  const sign = /[1-9]/.test(whole + fraction) ? m[1] : '';
  return `${sign}${whole}${fraction ? `.${fraction}` : ''}`;
}

export function MoneyInput({ value, onChange, currency, negative = false, strictPlaces = false, size, readOnly, onFocus, onBlur, ...rest }: MoneyInputProps) {
  const [focused, setFocused] = useState(false);
  const change = (event: ChangeEvent<HTMLInputElement>) => {
    const next = normalise(event.target.value);
    if (amountForm(negative, strictPlaces ? currency.decimal_places : 4).test(next)) onChange(next);
  };
  // Written with the currency's places on entering and on leaving, so the API's "1250.5000" never
  // shows its four places while typed in.
  const settle = () => {
    const fitted = fit(value, currency.decimal_places);
    if (fitted !== value && !readOnly) onChange(fitted);
  };
  const blur = (event: FocusEvent<HTMLInputElement>) => {
    setFocused(false);
    settle();
    onBlur?.(event);
  };
  // Read-only, it reads like the rest of the page: grouped, with the currency's places. While typed
  // in, it shows exactly what was typed; otherwise the currency's places.
  const amount = /^-?\d+(\.\d+)?$/.test(value);
  const shown = readOnly && amount ? formatMoney(value, currency.decimal_places) : focused ? value : fit(value, currency.decimal_places);

  return (
    <Input.Root dir='ltr' size={size} hasError={rest['aria-invalid'] === true || rest['aria-invalid'] === 'true'}>
      <Input.Wrapper>
        <Input.Input
          autoComplete='off'
          placeholder={fit('0', currency.decimal_places)}
          {...rest}
          type='text'
          inputMode='decimal'
          readOnly={readOnly}
          value={shown}
          onChange={change}
          onFocus={(event) => {
            setFocused(true);
            settle();
            onFocus?.(event);
          }}
          onBlur={blur}
          className='num text-end'
        />
      </Input.Wrapper>
      <Input.Affix>{currency.code}</Input.Affix>
    </Input.Root>
  );
}

export type DecimalInputProps = Omit<ComponentProps<'input'>, 'value' | 'onChange' | 'size' | 'type' | 'className'> & {
  /** A decimal string, "" when empty. */
  value: string;
  onChange: (value: string) => void;
  /** The most decimals taken: four for a quantity, eight for a rate. */
  places?: number;
  size?: 'medium' | 'small' | 'xsmall';
};

/** A quantity or a rate: typed and given back as MoneyInput's amount, with no currency and shown as typed. */
export function DecimalInput({ value, onChange, places = 4, size, ...rest }: DecimalInputProps) {
  return (
    <Input.Root dir='ltr' size={size} hasError={rest['aria-invalid'] === true || rest['aria-invalid'] === 'true'}>
      <Input.Wrapper>
        <Input.Input
          autoComplete='off'
          {...rest}
          type='text'
          inputMode='decimal'
          value={value}
          onChange={(event) => {
            const next = normalise(event.target.value);
            if (amountForm(false, places).test(next)) onChange(next);
          }}
          className='num text-end'
        />
      </Input.Wrapper>
    </Input.Root>
  );
}
