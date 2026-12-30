import { fireEvent, render, screen, within } from '@testing-library/react';
import { memo, useEffect, useState } from 'react';
import { FormProvider, useForm } from 'react-hook-form';
import { describe, expect, it, vi } from 'vitest';
import { Providers } from '@/app/providers';
import * as Input from '@/components/ui/input';
import type { Money } from '@/lib/money';
import { DateInput } from './date-input';
import { FormField } from './form-field';
import { DecimalInput, MoneyInput } from './money-input';

// PK-00-P4-14: FormField, MoneyInput, DateInput (ui-prompts UI-4).

const ILS = { code: 'ILS', decimal_places: 2 };
const JOD = { code: 'JOD', decimal_places: 3 };

function AmountField({ initial = '', currency = ILS, onChange, negative }: { initial?: Money; currency?: typeof ILS; onChange?: (v: Money) => void; negative?: boolean }) {
  const [value, setValue] = useState<Money>(initial);
  return (
    <FormField name='amount' label='المبلغ'>
      {(control) => (
        <MoneyInput
          {...control}
          value={value}
          currency={currency}
          negative={negative}
          onChange={(next) => {
            onChange?.(next);
            setValue(next);
          }}
        />
      )}
    </FormField>
  );
}

function DateField({ initial = '', onChange }: { initial?: string; onChange?: (v: string) => void }) {
  const [value, setValue] = useState(initial);
  return (
    <FormField name='entry_date' label='التاريخ'>
      {(control) => (
        <DateInput
          {...control}
          value={value}
          onChange={(next) => {
            onChange?.(next);
            setValue(next);
          }}
        />
      )}
    </FormField>
  );
}

describe('shared inputs', () => {
  it('the field shows the server error beside it and links it', () => {
    render(
      <Providers>
        <FormField name='email' label='البريد الإلكتروني' hint='يصله رابط التفعيل' required errors={{ email: ['البريد مستخدم في هذه الشركة'] }}>
          {(control) => (
            <Input.Root hasError={control['aria-invalid']}>
              <Input.Wrapper>
                <Input.Input {...control} dir='ltr' />
              </Input.Wrapper>
            </Input.Root>
          )}
        </FormField>
      </Providers>,
    );
    // The label names the control; the hint and the server's error describe it.
    const input = screen.getByLabelText(/البريد الإلكتروني/);
    expect(input.tagName).toBe('INPUT');
    expect(input).toHaveAttribute('aria-invalid', 'true');
    expect(input).toBeRequired();
    expect(input).toHaveAccessibleDescription(/يصله رابط التفعيل/);
    expect(input).toHaveAccessibleDescription(/البريد مستخدم في هذه الشركة/);
    // Beside it: inside the same field, right under the control.
    const field = input.closest('[data-field="email"]') as HTMLElement;
    expect(within(field).getByText('البريد مستخدم في هذه الشركة')).toBeVisible();

    // A field with no error is not marked invalid.
    render(
      <Providers>
        <FormField name='name' label='الاسم' errors={{ email: ['البريد مستخدم في هذه الشركة'] }}>
          {(control) => <input {...control} />}
        </FormField>
      </Providers>,
    );
    expect(screen.getByLabelText('الاسم')).not.toHaveAttribute('aria-invalid');
  });

  it('the field shows the error React Hook Form holds for it, nested names included', async () => {
    // A memoised row, as the lines of a document are.
    const Row = memo(() => (
      <FormField name='lines.2.debit' label='مدين'>
        {(control) => <input {...control} />}
      </FormField>
    ));
    function Form() {
      const form = useForm({ defaultValues: { lines: [{ debit: '' }, { debit: '' }, { debit: '' }] } });
      useEffect(() => form.setError('lines.2.debit', { type: 'server', message: 'المبلغ غير صالح' }), [form]);
      return (
        <FormProvider {...form}>
          <Row />
        </FormProvider>
      );
    }
    render(
      <Providers>
        <Form />
      </Providers>,
    );
    expect(await screen.findByText('المبلغ غير صالح')).toBeInTheDocument();
    expect(screen.getByLabelText('مدين')).toHaveAccessibleDescription('المبلغ غير صالح');
  });

  it('money input keeps "1250.5" as the string "1250.5" and refuses a fifth decimal', () => {
    const onChange = vi.fn();
    render(
      <Providers>
        <AmountField onChange={onChange} />
      </Providers>,
    );
    const input = screen.getByLabelText('المبلغ') as HTMLInputElement;
    // Left to right inside the Arabic form, the decimal keyboard, the currency beside it.
    expect(input.closest('[dir="ltr"]')).not.toBeNull();
    expect(input).toHaveAttribute('inputmode', 'decimal');
    expect(screen.getByText('ILS')).toBeInTheDocument();

    fireEvent.focus(input);
    fireEvent.change(input, { target: { value: '1250.5' } });
    expect(onChange).toHaveBeenLastCalledWith('1250.5');
    expect(input.value).toBe('1250.5');

    // Four decimals are taken; a fifth is refused and the value stays as it was.
    fireEvent.change(input, { target: { value: '1250.1234' } });
    expect(input.value).toBe('1250.1234');
    onChange.mockClear();
    fireEvent.change(input, { target: { value: '1250.12345' } });
    expect(onChange).not.toHaveBeenCalled();
    expect(input.value).toBe('1250.1234');

    // Letters, a second point, an exponent and a minus (where not allowed) are refused too.
    for (const typed of ['12a', '1.2.3', '1e3', '-5']) {
      fireEvent.change(input, { target: { value: typed } });
      expect(input.value).toBe('1250.1234');
    }
    expect(onChange).not.toHaveBeenCalled();

    // Never a number: a value a float cannot hold comes back digit for digit.
    fireEvent.change(input, { target: { value: '12345678901234.1234' } });
    expect(onChange).toHaveBeenLastCalledWith('12345678901234.1234');
    fireEvent.change(input, { target: { value: '0.10' } });
    expect(onChange).toHaveBeenLastCalledWith('0.10');

    // Arabic-Indic digits and a pasted thousands separator are read as the amount.
    fireEvent.change(input, { target: { value: '١٬٢٥٠٫٥' } });
    expect(onChange).toHaveBeenLastCalledWith('1250.5');
    fireEvent.change(input, { target: { value: '1,250.5' } });
    expect(onChange).toHaveBeenLastCalledWith('1250.5');
    // A comma that does not group thousands is refused: "1.250,50" is never read as 1.2505.
    onChange.mockClear();
    fireEvent.change(input, { target: { value: '1.250,50' } });
    expect(onChange).not.toHaveBeenCalled();

    // On leaving the field it shows the currency's places, by string.
    fireEvent.blur(input);
    expect(onChange).toHaveBeenLastCalledWith('1250.50');
    expect(input.value).toBe('1250.50');
    for (const call of onChange.mock.calls) expect(typeof call[0]).toBe('string');
  });

  it('money input pads by the currency, allows a minus only where asked, and reads out when read-only', () => {
    const { unmount } = render(
      <Providers>
        <AmountField initial='7' currency={JOD} negative />
      </Providers>,
    );
    const input = screen.getByLabelText('المبلغ') as HTMLInputElement;
    fireEvent.focus(input);
    fireEvent.blur(input);
    expect(input.value).toBe('7.000');
    fireEvent.focus(input);
    fireEvent.change(input, { target: { value: '-30.25' } });
    expect(input.value).toBe('-30.25');
    fireEvent.change(input, { target: { value: '.5' } });
    fireEvent.blur(input);
    expect(input.value).toBe('0.500');
    // Leading zeros go and a minus zero is zero.
    fireEvent.focus(input);
    fireEvent.change(input, { target: { value: '-007' } });
    fireEvent.blur(input);
    expect(input.value).toBe('-7.000');
    fireEvent.focus(input);
    fireEvent.change(input, { target: { value: '-0' } });
    fireEvent.blur(input);
    expect(input.value).toBe('0.000');
    // An empty amount stays empty, never 0.
    fireEvent.focus(input);
    fireEvent.change(input, { target: { value: '' } });
    fireEvent.blur(input);
    expect(input.value).toBe('');
    unmount();

    // The API's four places are shown with the currency's places before the field is touched.
    const api = render(
      <Providers>
        <AmountField initial='1250.5000' />
      </Providers>,
    );
    expect(screen.getByLabelText('المبلغ')).toHaveValue('1250.50');
    fireEvent.focus(screen.getByLabelText('المبلغ'));
    expect(screen.getByLabelText('المبلغ')).toHaveValue('1250.50');
    api.unmount();

    render(
      <Providers>
        <MoneyInput aria-label='الرصيد' value='1250.5000' currency={ILS} readOnly onChange={() => {}} />
      </Providers>,
    );
    const shown = screen.getByLabelText('الرصيد');
    expect(shown).toHaveAttribute('readonly');
    expect(shown).toHaveValue('1,250.50');
  });

  it('date input shows 01/03/2026 and gives 2026-03-01', () => {
    const onChange = vi.fn();
    render(
      <Providers>
        <DateField initial='2026-03-01' onChange={onChange} />
      </Providers>,
    );
    const input = screen.getByLabelText('التاريخ') as HTMLInputElement;
    expect(input.value).toBe('01/03/2026');
    expect(input.closest('[dir="ltr"]')).not.toBeNull();

    // Typing works without the calendar; the form gets YYYY-MM-DD.
    fireEvent.change(input, { target: { value: '15/04/2026' } });
    expect(onChange).toHaveBeenLastCalledWith('2026-04-15');
    fireEvent.change(input, { target: { value: '1/3/2026' } });
    expect(onChange).toHaveBeenLastCalledWith('2026-03-01');
    fireEvent.blur(input);
    expect(input.value).toBe('01/03/2026');

    // A day that does not exist, or a date half typed, gives no date; the typed text stays.
    fireEvent.change(input, { target: { value: '31/02/2026' } });
    expect(onChange).toHaveBeenLastCalledWith('');
    expect(input.value).toBe('31/02/2026');
    fireEvent.change(input, { target: { value: '٠١/٠٣/٢٠٢٦' } });
    expect(onChange).toHaveBeenLastCalledWith('2026-03-01');
    // A year needs its four digits.
    fireEvent.change(input, { target: { value: '01/03/0999' } });
    expect(onChange).toHaveBeenLastCalledWith('');
  });

  it('a kept text that is no date is shown when its form comes back, with `keepTyped`', () => {
    render(
      <Providers>
        <DateInput aria-label='مع' keepTyped value='31/02/2026' onChange={() => {}} />
        <DateInput aria-label='بلا' value='31/02/2026' onChange={() => {}} />
      </Providers>,
    );
    expect(screen.getByRole('textbox', { name: 'مع' })).toHaveValue('31/02/2026');
    expect(screen.getByRole('textbox', { name: 'بلا' })).toHaveValue('');
  });

  it('an optional date keeps a text that is no date for its form to refuse, with `keepTyped`', () => {
    const onChange = vi.fn();
    function Optional() {
      const [value, setValue] = useState('');
      return (
        <DateInput
          aria-label='تاريخ الاستحقاق'
          keepTyped
          value={value}
          onChange={(next) => {
            onChange(next);
            setValue(next);
          }}
        />
      );
    }
    render(
      <Providers>
        <Optional />
      </Providers>,
    );
    const input = screen.getByLabelText('تاريخ الاستحقاق');
    fireEvent.change(input, { target: { value: '31/02/2026' } });
    expect(onChange).toHaveBeenLastCalledWith('31/02/2026');
    fireEvent.blur(input);
    expect(input).toHaveValue('31/02/2026');
    fireEvent.change(input, { target: { value: '1/3/2026' } });
    expect(onChange).toHaveBeenLastCalledWith('2026-03-01');
    fireEvent.change(input, { target: { value: '' } });
    expect(onChange).toHaveBeenLastCalledWith('');
  });

  it('a quantity or a rate is typed as a decimal string, Arabic digits read as 0-9, and anything else refused', () => {
    const onChange = vi.fn();
    render(
      <Providers>
        <DecimalInput aria-label='الكمية' value='2' onChange={onChange} />
        <DecimalInput aria-label='سعر الصرف' places={8} value='' onChange={onChange} />
      </Providers>,
    );
    const quantity = screen.getByLabelText('الكمية');
    expect(quantity).toHaveAttribute('inputmode', 'decimal');
    expect(quantity.closest('[dir="ltr"]')).not.toBeNull();
    fireEvent.change(quantity, { target: { value: '٢٫٥' } });
    expect(onChange).toHaveBeenLastCalledWith('2.5');
    onChange.mockClear();
    for (const value of ['2x', '-2', '2.12345', '1.250,50']) fireEvent.change(quantity, { target: { value } });
    expect(onChange).not.toHaveBeenCalled();
    fireEvent.change(screen.getByLabelText('سعر الصرف'), { target: { value: '3.70551234' } });
    expect(onChange).toHaveBeenLastCalledWith('3.70551234');
  });

  it('date input picks from a calendar with Levantine months and weeks from Saturday', async () => {
    const onChange = vi.fn();
    render(
      <Providers>
        <DateField initial='2026-03-01' onChange={onChange} />
      </Providers>,
    );
    fireEvent.click(screen.getByRole('button', { name: 'فتح التقويم' }));
    const grid = await screen.findByRole('grid', { name: 'آذار 2026' });
    expect(screen.getByText('آذار 2026')).toBeInTheDocument();
    // The week row is hidden from screen readers (each day's button names its weekday): Saturday first.
    expect(within(grid).getAllByRole('columnheader', { hidden: true })[0]).toHaveAttribute('aria-label', 'السبت');
    expect(within(grid).getByRole('button', { name: /^الأحد، 1 آذار 2026/ })).toBeInTheDocument();
    fireEvent.click(within(grid).getByRole('button', { name: /15/ }));
    expect(onChange).toHaveBeenLastCalledWith('2026-03-15');
    expect((screen.getByLabelText('التاريخ') as HTMLInputElement).value).toBe('15/03/2026');
  });
});
