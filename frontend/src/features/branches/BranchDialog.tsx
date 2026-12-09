import { zodResolver } from '@hookform/resolvers/zod';
import { useForm } from 'react-hook-form';
import { useTranslation } from 'react-i18next';
import { FormDialog } from '@/components/shared/form-dialog';
import { FormField } from '@/components/shared/form-field';
import { toast } from '@/components/shared/toast';
import * as Input from '@/components/ui/input';
import * as Textarea from '@/components/ui/textarea';
import { FailureAlert } from '@/features/auth/failure';
import { useSaveBranch, type Branch } from './api';
import { branchSchema, type BranchForm, type BranchValues } from './schema';

// The dialog form of S1-11 on the shared FormDialog: "فرع جديد" or "تعديل فرع", the four fields in one
// column. A refused field shows beside it (the code taken), any other refusal (`plan_limit_reached`,
// offline) at the top; Escape and "إلغاء" ask first when a field changed (decision 93).

const FIELDS = ['code', 'name', 'address', 'phone'] as const;
const FORM_ID = 'branch-form';

export function BranchDialog({ branch, onClose }: { branch: Branch | undefined; onClose: () => void }) {
  const { t } = useTranslation();
  const save = useSaveBranch(branch?.id);
  const form = useForm<BranchForm, unknown, BranchValues>({
    resolver: zodResolver(branchSchema(t)),
    defaultValues: { code: branch?.code ?? '', name: branch?.name ?? '', address: branch?.address ?? '', phone: branch?.phone ?? '' },
  });

  const text = (name: 'code' | 'name' | 'phone', extra: { ltr?: boolean; type?: string; required?: boolean } = {}) => (
    <FormField name={name} label={t(`branches.form.${name}`)} required={extra.required}>
      {(props) => (
        <Input.Root hasError={props['aria-invalid']}>
          <Input.Wrapper>
            <Input.Input {...props} {...form.register(name)} type={extra.type ?? 'text'} dir={extra.ltr ? 'ltr' : undefined} autoComplete='off' />
          </Input.Wrapper>
        </Input.Root>
      )}
    </FormField>
  );

  return (
    <FormDialog
      title={t(branch ? 'branches.form.editTitle' : 'branches.form.newTitle')}
      id={FORM_ID}
      form={form}
      fields={FIELDS}
      save={save}
      onSaved={() => toast.show({ message: t(branch ? 'branches.form.saved' : 'branches.form.added') })}
      onClose={onClose}
      // Opened from the row menu, the opener (the menu item) is gone: the row takes the focus instead.
      returnFocus={() => (branch ? document.querySelector<HTMLElement>(`tr[data-row-id="${branch.id}"]`) : null)}
      failure={FailureAlert}
    >
      {text('code', { ltr: true, required: true })}
      {text('name', { required: true })}
      <FormField name='address' label={t('branches.form.address')}>
        {(props) => <Textarea.Root simple {...props} {...form.register('address')} rows={2} hasError={props['aria-invalid']} />}
      </FormField>
      {text('phone', { ltr: true, type: 'tel' })}
    </FormDialog>
  );
}
