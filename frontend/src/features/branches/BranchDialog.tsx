import { zodResolver } from '@hookform/resolvers/zod';
import { useState } from 'react';
import { FormProvider, useForm } from 'react-hook-form';
import { useTranslation } from 'react-i18next';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { FormField } from '@/components/shared/form-field';
import { toast } from '@/components/shared/toast';
import * as Button from '@/components/ui/button';
import * as Input from '@/components/ui/input';
import * as Modal from '@/components/ui/modal';
import * as Textarea from '@/components/ui/textarea';
import { ApiError } from '@/lib/api';
import { FailureAlert } from '@/features/auth/failure';
import { useSaveBranch, type Branch } from './api';
import { branchSchema, type BranchForm, type BranchValues } from './schema';

// The dialog form of S1-11 (ui-prompts 1.3): "فرع جديد" or "تعديل فرع", the four fields in one column,
// "حفظ" first and "إلغاء". A refused field shows beside it (the code taken), any other refusal
// (`plan_limit_reached`, offline) at the top of the dialog, which stays open with what was typed.
// Enter in a one-line field saves; Escape and "إلغاء" close it, asking first when a field changed,
// and never while it saves. On a phone it takes the whole screen.

const FIELDS = ['code', 'name', 'address', 'phone'] as const;
const FORM_ID = 'branch-form';

export function BranchDialog({ branch, onClose }: { branch: Branch | undefined; onClose: () => void }) {
  const { t } = useTranslation();
  const save = useSaveBranch(branch?.id);
  const [leaving, setLeaving] = useState(false);
  // The dialog has no trigger: it gives the focus back to whatever opened it (the row, "فرع جديد").
  const [opener] = useState(() => (document.activeElement instanceof HTMLElement ? document.activeElement : null));
  const form = useForm<BranchForm, unknown, BranchValues>({
    resolver: zodResolver(branchSchema(t)),
    defaultValues: { code: branch?.code ?? '', name: branch?.name ?? '', address: branch?.address ?? '', phone: branch?.phone ?? '' },
  });
  const busy = save.isPending;

  const submit = form.handleSubmit((values) =>
    save.mutate(values, {
      onSuccess: () => {
        toast.show({ message: t(branch ? 'branches.form.saved' : 'branches.form.added') });
        onClose();
      },
      onError: (error) => {
        if (!(error instanceof ApiError && error.status === 422)) return;
        const refused = FIELDS.filter((name) => error.errors[name]?.[0]);
        for (const name of refused) form.setError(name, { type: 'server', message: error.errors[name]?.[0] }, { shouldFocus: name === refused[0] });
      },
    }),
  );

  const leave = () => {
    if (busy) return;
    if (form.formState.isDirty) setLeaving(true);
    else onClose();
  };

  // A 422 whose fields are all here shows beside them; anything else at the top.
  const fieldRefusal = save.error instanceof ApiError && save.error.status === 422 && FIELDS.some((name) => save.error instanceof ApiError && save.error.errors[name]);
  const message = save.error && !fieldRefusal && <FailureAlert error={save.error} />;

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
    <>
      <Modal.Root open onOpenChange={(open) => !open && leave()}>
        <Modal.Content
          aria-describedby={undefined}
          fullOnPhone
          showClose={!busy}
          onCloseAutoFocus={(event) => {
            event.preventDefault();
            // Opened from the row menu, the opener (the menu item) is gone: the row takes the focus instead.
            const row = branch && document.querySelector<HTMLElement>(`tr[data-row-id="${branch.id}"]`);
            (opener?.isConnected ? opener : row)?.focus();
          }}
          // Clicking outside never drops what was typed.
          onInteractOutside={(event) => event.preventDefault()}
        >
          <Modal.Header title={t(branch ? 'branches.form.editTitle' : 'branches.form.newTitle')} />
          <FormProvider {...form}>
            <Modal.Body className='max-md:flex-1'>
              <form id={FORM_ID} noValidate className='flex flex-col gap-4' onSubmit={(event) => void submit(event)}>
                {message}
                <fieldset disabled={busy} className='contents'>
                  {text('code', { ltr: true, required: true })}
                  {text('name', { required: true })}
                  <FormField name='address' label={t('branches.form.address')}>
                    {(props) => <Textarea.Root simple {...props} {...form.register('address')} rows={2} hasError={props['aria-invalid']} />}
                  </FormField>
                  {text('phone', { ltr: true, type: 'tel' })}
                </fieldset>
              </form>
            </Modal.Body>
          </FormProvider>
          {/* The main action first, at the start side, then "إلغاء". */}
          <Modal.Footer>
            <Button.Root type='submit' form={FORM_ID} variant='primary' mode='filled' size='small' className='w-full' disabled={busy} aria-busy={busy}>
              {busy ? t('branches.form.saving') : t('branches.form.save')}
            </Button.Root>
            <Button.Root type='button' variant='neutral' mode='stroke' size='small' className='w-full' onClick={leave} disabled={busy}>
              {t('branches.form.cancel')}
            </Button.Root>
          </Modal.Footer>
        </Modal.Content>
      </Modal.Root>
      <ConfirmDialog
        open={leaving}
        onOpenChange={setLeaving}
        title={t('users.form.leaveTitle')}
        body={t('users.form.leaveBody')}
        confirmLabel={t('users.form.leave')}
        tone='error'
        onConfirm={onClose}
      />
    </>
  );
}
