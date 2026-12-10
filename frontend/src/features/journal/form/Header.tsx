import { Controller, useFormContext } from 'react-hook-form';
import { useTranslation } from 'react-i18next';
import { DateInput } from '@/components/shared/date-input';
import { FormField } from '@/components/shared/form-field';
import * as Input from '@/components/ui/input';
import * as Select from '@/components/ui/select';
import type { Branch } from '@/features/branches/api';
import { NO_BRANCH, type EntryForm } from './schema';

// The header of S2-06 (part 1, item 3), in a grid from start to end: date, branch, reference; then the
// description across the full width. The branch select lists the active branches, and the entry's own one
// when it was switched off since; «بلا فرع» leaves it empty (the branch is optional).

export function EntryHeader({ branches, own }: { branches: Branch[]; own: { id: number; name: string } | null }) {
  const { t } = useTranslation();
  const { control, register } = useFormContext<EntryForm>();
  const label = (name: string) => t(`journal.form.${name}`);
  const options = [...branches.map((branch) => ({ id: branch.id, name: branch.name })), ...(own && !branches.some((branch) => branch.id === own.id) ? [own] : [])];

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
      <FormField name='branch_id' label={label('branch')}>
        {({ id, 'aria-describedby': describedBy, 'aria-invalid': invalid }) => (
          <Controller
            name='branch_id'
            control={control}
            render={({ field }) => (
              <Select.Root value={field.value} onValueChange={field.onChange} hasError={invalid}>
                <Select.Trigger ref={field.ref} id={id} aria-describedby={describedBy} aria-invalid={invalid} onBlur={field.onBlur}>
                  <Select.Value placeholder={label('chooseBranch')} />
                </Select.Trigger>
                <Select.Content>
                  <Select.Item value={NO_BRANCH}>{label('noBranch')}</Select.Item>
                  {options.map((branch) => (
                    <Select.Item key={branch.id} value={String(branch.id)}>
                      {branch.name}
                    </Select.Item>
                  ))}
                </Select.Content>
              </Select.Root>
            )}
          />
        )}
      </FormField>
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
