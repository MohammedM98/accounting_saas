import { Controller, useFormContext } from 'react-hook-form';
import { useTranslation } from 'react-i18next';
import { FormField } from '@/components/shared/form-field';
import * as Select from '@/components/ui/select';
import { NO_BRANCH, type Branch } from './api';

// The branch of a document form (S2-06, S3-06), its form's `branch_id`: the active branches, and the
// document's own one when it was switched off since; «بلا فرع» leaves it empty (the branch is optional).

export function BranchField({ branches, own }: { branches: Branch[]; own: { id: number; name: string } | null }) {
  const { t } = useTranslation();
  const { control } = useFormContext<{ branch_id: string }>();
  const options = [...branches.map((branch) => ({ id: branch.id, name: branch.name })), ...(own && !branches.some((branch) => branch.id === own.id) ? [own] : [])];

  return (
    <FormField name='branch_id' label={t('branches.field.label')}>
      {({ id, 'aria-describedby': describedBy, 'aria-invalid': invalid }) => (
        <Controller
          name='branch_id'
          control={control}
          render={({ field }) => (
            <Select.Root value={field.value} onValueChange={field.onChange} hasError={invalid}>
              <Select.Trigger ref={field.ref} id={id} aria-describedby={describedBy} aria-invalid={invalid} onBlur={field.onBlur}>
                <Select.Value placeholder={t('branches.field.choose')} />
              </Select.Trigger>
              <Select.Content>
                <Select.Item value={NO_BRANCH}>{t('branches.field.none')}</Select.Item>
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
  );
}
