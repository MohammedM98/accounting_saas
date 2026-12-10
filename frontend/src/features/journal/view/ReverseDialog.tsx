import { zodResolver } from '@hookform/resolvers/zod';
import { useEffect } from 'react';
import { Controller, useForm, useWatch } from 'react-hook-form';
import { Trans, useTranslation } from 'react-i18next';
import { z } from 'zod';
import { DateInput } from '@/components/shared/date-input';
import { FormDialog } from '@/components/shared/form-dialog';
import { FormField } from '@/components/shared/form-field';
import * as Input from '@/components/ui/input';
import { ApiError } from '@/lib/api';
import { formatDate } from '@/lib/date';
import { formatMoney } from '@/lib/money';
import { FailureAlert } from '@/features/auth/failure';
import { useReverseEntry, type EntryView } from './api';
import { useBase } from './Print';

// "عكس القيد" of S2-07 part 3: the reversal's date (today in the company's time zone, given by the page;
// an opening entry's own date, fixed, V-16) and its description ("عكس القيد JV-…"), with the sentence of
// what will be booked: the chosen date and the entry's own total from its head. The server refuses the
// rest (`already_reversed`, `period_locked` on `entry_date`, a date before the entry's): a refusal on the
// date shows beside it and at the top, as S2-06 shows one. Focus starts on the date (part 7).

const FIELDS = ['entry_date', 'description'] as const;
const FORM_ID = 'reverse-entry-form';

export function ReverseDialog({ entry, today, onReversed, onClose }: { entry: EntryView; today: string; onReversed: (made: EntryView) => void; onClose: () => void }) {
  const { t } = useTranslation();
  const base = useBase();
  const save = useReverseEntry(entry.id);
  const opening = entry.type === 'opening';
  const schema = z.object({
    entry_date: z.string().min(1, t('journal.form.dateRequired')),
    description: z.string().trim().min(1, t('journal.form.descriptionRequired')).max(500, t('journal.form.descriptionLong')),
  });
  const form = useForm({
    resolver: zodResolver(schema),
    // Today, but never before the entry's own date (part 3): two `YYYY-MM-DD` strings compared, no date arithmetic.
    defaultValues: { entry_date: opening || today < entry.entry_date ? entry.entry_date : today, description: t('journal.view.reverseDescription', { number: entry.number }) },
  });
  const date = useWatch({ control: form.control, name: 'entry_date' });

  useEffect(() => {
    form.setFocus('entry_date');
  }, [form]);

  // A posting refusal on the date is a 409, which FormDialog keeps at the top: it shows beside the date too.
  const error = save.error;
  useEffect(() => {
    const message = error instanceof ApiError && error.status !== 422 ? error.errors.entry_date?.[0] : undefined;
    if (message) form.setError('entry_date', { type: 'server', message });
  }, [error, form]);

  return (
    <FormDialog
      title={t('journal.view.reverse')}
      id={FORM_ID}
      form={form}
      fields={FIELDS}
      save={save}
      submit={{ label: t('journal.view.reverseConfirm'), busy: t('journal.view.reversing') }}
      onSaved={(answer) => onReversed((answer as { data: EntryView }).data)}
      onClose={onClose}
      returnFocus={() => document.querySelector<HTMLElement>('main h1')}
      failure={FailureAlert}
    >
      <FormField name='entry_date' label={t('journal.view.reverseDate')} required hint={opening ? t('journal.view.openingDate') : undefined}>
        {({ required, ...props }) => (
          <Controller
            control={form.control}
            name='entry_date'
            render={({ field: { ref, value, onChange, onBlur } }) => <DateInput {...props} ref={ref} value={value} onChange={onChange} onBlur={onBlur} readOnly={opening} aria-required={required} />}
          />
        )}
      </FormField>
      <FormField name='description' label={t('journal.view.description')} required>
        {(props) => (
          <Input.Root hasError={props['aria-invalid']}>
            <Input.Wrapper>
              <Input.Input {...props} {...form.register('description')} autoComplete='off' maxLength={500} />
            </Input.Wrapper>
          </Input.Root>
        )}
      </FormField>
      <p>
        <Trans
          i18nKey='journal.view.reverseBody'
          values={{ date: date ? formatDate(date) : '…', total: entry.total_debit ? formatMoney(entry.total_debit, base.decimal_places) : '…' }}
          components={{ num: <bdi dir='ltr' /> }}
        />
      </p>
    </FormDialog>
  );
}
