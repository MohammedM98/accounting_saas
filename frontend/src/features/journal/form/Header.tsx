import { Controller, useFormContext } from 'react-hook-form';
import { useTranslation } from 'react-i18next';
import { DateInput } from '@/components/shared/date-input';
import { FormField } from '@/components/shared/form-field';
import * as Input from '@/components/ui/input';
import type { Branch } from '@/features/branches/api';
import { BranchField } from '@/features/branches/BranchField';
import type { EntryForm } from './schema';

// The header of S2-06 (part 1, item 3), in a grid from start to end: date, branch, reference; then the
// description across the full width.

export function EntryHeader({ branches, own }: { branches: Branch[]; own: { id: number; name: string } | null }) {
  const { t } = useTranslation();
  const { control, register } = useFormContext<EntryForm>();
  const label = (name: string) => t(`journal.form.${name}`);

  return (
    <>
      <FormField name='entry_date' label={label('date')} required>
        {(props) => (
          <Controller
            name='entry_date'
            control={control}
            render={({ field }) => <DateInput {...props} ref={field.ref} value={field.value} onChange={field.onChange} onBlur={field.onBlur} />}
          />
        )}
      </FormField>
      <BranchField branches={branches} own={own} />
      <FormField name='reference' label={label('reference')}>
        {(props) => (
          <Input.Root hasError={props['aria-invalid']}>
            <Input.Wrapper>
              <Input.Input {...props} {...register('reference')} type='text' autoComplete='off' />
            </Input.Wrapper>
          </Input.Root>
        )}
      </FormField>
      <div className='col-span-full'>
        <FormField name='description' label={label('description')} required>
          {(props) => (
            <Input.Root hasError={props['aria-invalid']}>
              <Input.Wrapper>
                <Input.Input {...props} {...register('description')} type='text' autoComplete='off' />
              </Input.Wrapper>
            </Input.Root>
          )}
        </FormField>
      </div>
    </>
  );
}
