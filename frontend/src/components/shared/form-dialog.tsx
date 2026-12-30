import type { UseMutationResult } from '@tanstack/react-query';
import { useEffect, useState, type ComponentType, type ReactNode } from 'react';
import { FormProvider, type FieldValues, type Path, type UseFormReturn } from 'react-hook-form';
import { useTranslation } from 'react-i18next';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import * as Button from '@/components/ui/button';
import * as Modal from '@/components/ui/modal';
import { ApiError } from '@/lib/api';
import { bottomBar } from '@/lib/bottom-bar';

// The dialog form of a list screen (ui-prompts 1.3: S1-11's branch, S2-03's currency and rate, S2-04's new year): the
// fields in one column, "حفظ" first and "إلغاء". A 422 whose fields are all here shows beside them, with
// the focus on the first refused one; any other refusal at the top. The dialog stays open with what was
// typed. Enter in a field saves; Escape, the close button and "إلغاء" close it, asking first when a
// field changed (decision 93), and never while it saves; a click outside never drops what was typed. On a phone it
// takes the whole screen. It has no trigger: the focus goes back to what opened it, else `returnFocus`.

export type FormDialogProps<Form extends FieldValues, Values> = {
  title: string;
  /** The form's id, for the footer's submit button. */
  id: string;
  form: UseFormReturn<Form, unknown, Values>;
  /** The fields a 422 may name, in the dialog's order. */
  fields: readonly Path<Form>[];
  save: UseMutationResult<unknown, Error, Values>;
  /** After the save succeeded (the toast, a move); the dialog closes itself. */
  onSaved: (answer: unknown) => void;
  onClose: () => void;
  /** Where the focus goes when what opened the dialog is gone (a row menu's item): its row. */
  returnFocus: () => HTMLElement | null;
  /** How a refusal that names no field here shows at the top (the screens' FailureAlert). */
  failure: ComponentType<{ error: unknown }>;
  /** The main button's words when the form sends rather than saves (S5-01 "إرسال الطلب"), and while it sends. */
  submit?: { label: string; busy: string };
  children: ReactNode;
};

export function FormDialog<Form extends FieldValues, Values>({
  title,
  id,
  form,
  fields,
  save,
  onSaved,
  onClose,
  returnFocus,
  failure: Failure,
  submit: words,
  children,
}: FormDialogProps<Form, Values>) {
  const { t } = useTranslation();
  const [leaving, setLeaving] = useState(false);
  const [opener] = useState(() => (document.activeElement instanceof HTMLElement ? document.activeElement : null));
  const busy = save.isPending;
  // Read while rendering, so the form tracks it: a closing dialog with changes asks first.
  const dirty = form.formState.isDirty;
  const error = save.error;
  // A 422's field messages show, and the first refused field takes the focus, once the fieldset is
  // enabled again: both in one step, so the message never shows on a field that has not the focus yet.
  useEffect(() => {
    if (busy || !(error instanceof ApiError && error.status === 422)) return;
    const refused = fields.filter((name) => error.errors[name]?.[0]);
    for (const name of refused) form.setError(name, { type: 'server', message: error.errors[name]?.[0] });
    if (refused[0]) form.setFocus(refused[0]);
  }, [busy, error, fields, form]);

  // Awaited rather than through mutate's own callbacks, which are dropped when the dialog is mounted again
  // while it saves (S2-04's first year brings the end pane, which moves the list).
  const submit = form.handleSubmit(async (values) => {
    let answer: unknown;
    try {
      answer = await save.mutateAsync(values);
    } catch {
      return; // Shown from save.error, beside the fields or at the top.
    }
    onSaved(answer);
    onClose();
  });

  const leave = () => {
    if (busy) return;
    if (dirty) setLeaving(true);
    else onClose();
  };

  // Only a refusal whose fields are all here stays beside them; one that names another field shows at the top too.
  const fieldRefusal =
    error instanceof ApiError &&
    error.status === 422 &&
    Object.keys(error.errors).length > 0 &&
    Object.keys(error.errors).every((name) => (fields as readonly string[]).includes(name));

  return (
    <>
      <Modal.Root open onOpenChange={(open) => !open && leave()}>
        <Modal.Content
          aria-describedby={undefined}
          fullOnPhone
          showClose={!busy}
          onCloseAutoFocus={(event) => {
            event.preventDefault();
            (opener?.isConnected ? opener : returnFocus())?.focus();
          }}
          onInteractOutside={(event) => event.preventDefault()}
        >
          <Modal.Header title={title} />
          <FormProvider {...form}>
            <Modal.Body className='max-md:flex-1'>
              <form id={id} noValidate className='flex flex-col gap-4' onSubmit={(event) => void submit(event)}>
                {error && !fieldRefusal && <Failure error={error} />}
                <fieldset disabled={busy} className='contents'>
                  {children}
                </fieldset>
              </form>
            </Modal.Body>
          </FormProvider>
          {/* The main action first, at the start side, then "إلغاء". */}
          <Modal.Footer ref={bottomBar}>
            <Button.Root type='submit' form={id} variant='primary' mode='filled' size='small' className='w-full' disabled={busy} aria-busy={busy}>
              {busy ? (words?.busy ?? t('formDialog.saving')) : (words?.label ?? t('formDialog.save'))}
            </Button.Root>
            <Button.Root type='button' variant='neutral' mode='stroke' size='small' className='w-full' onClick={leave} disabled={busy}>
              {t('formDialog.cancel')}
            </Button.Root>
          </Modal.Footer>
        </Modal.Content>
      </Modal.Root>
      <ConfirmDialog
        open={leaving}
        onOpenChange={setLeaving}
        title={t('leaveGuard.title')}
        body={t('leaveGuard.body')}
        confirmLabel={t('leaveGuard.leave')}
        tone='error'
        onConfirm={onClose}
      />
    </>
  );
}
