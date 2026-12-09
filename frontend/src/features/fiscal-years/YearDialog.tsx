import { zodResolver } from '@hookform/resolvers/zod';
import { Controller, useForm } from 'react-hook-form';
import { useTranslation } from 'react-i18next';
import { DateInput } from '@/components/shared/date-input';
import { FormDialog } from '@/components/shared/form-dialog';
import { FormField } from '@/components/shared/form-field';
import { toast } from '@/components/shared/toast';
import * as Input from '@/components/ui/input';
import { FailureAlert } from '@/features/auth/failure';
import { useCreateYear, type FiscalYear, type NextYear } from './api';
import { yearSchema, type YearForm, type YearValues } from './schema';

// "سنة مالية جديدة" (S2-04): the name and the two dates, filled from the server's `meta.next_year`
// (decisions 82, 87), which the user may change. A save answers the year: the page selects it.

type Field = keyof YearForm;
const FIELDS: Field[] = ['name', 'start_date', 'end_date'];
const FORM_ID = 'fiscal-year-form';

export function YearDialog({ next, onCreated, onClose }: { next: NextYear; onCreated: (year: FiscalYear) => void; onClose: () => void }) {
  const { t } = useTranslation();
  const save = useCreateYear();
  const form = useForm<YearForm, unknown, YearValues>({
    resolver: zodResolver(yearSchema(t)),
    defaultValues: {
      name: next.name,
      start_date: next.start_date,
      end_date: next.end_date,
    },
  });

  const date = (name: 'start_date' | 'end_date') => (
    <FormField name={name} label={t(`fiscalYears.form.${name}`)} required>
      {({ required, ...props }) => (
        <Controller
          control={form.control}
          name={name}
          render={({ field: { ref, value, onChange, onBlur } }) => <DateInput {...props} ref={ref} value={value} onChange={onChange} onBlur={onBlur} aria-required={required} />}
        />
      )}
    </FormField>
  );

  return (
    <FormDialog
      title={t('fiscalYears.form.title')}
      id={FORM_ID}
      form={form}
      fields={FIELDS}
      save={save}
      onSaved={(answer) => {
        const year = (answer as { data: FiscalYear }).data;
        toast.show({
          message: t('fiscalYears.form.created', { name: year.name }),
        });
        onCreated(year);
      }}
      onClose={onClose}
      // The empty state's button is gone after the first year: the focus goes to the page's title.
      returnFocus={() => document.querySelector<HTMLElement>('main h1')}
      failure={FailureAlert}
    >
      <FormField name='name' label={t('fiscalYears.form.name')} required hint={t('fiscalYears.form.help')}>
        {(props) => (
          <Input.Root hasError={props['aria-invalid']}>
            <Input.Wrapper>
              <Input.Input {...props} {...form.register('name')} autoComplete='off' maxLength={20} />
            </Input.Wrapper>
          </Input.Root>
        )}
      </FormField>
      {date('start_date')}
      {date('end_date')}
    </FormDialog>
  );
}
