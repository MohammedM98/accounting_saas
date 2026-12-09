import { zodResolver } from '@hookform/resolvers/zod';
import { useEffect, useState } from 'react';
import { FormProvider, useForm, type Resolver } from 'react-hook-form';
import { useTranslation } from 'react-i18next';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { FormField } from '@/components/shared/form-field';
import { toast } from '@/components/shared/toast';
import * as Button from '@/components/ui/button';
import * as Input from '@/components/ui/input';
import * as Modal from '@/components/ui/modal';
import { ApiError } from '@/lib/api';
import { FailureAlert } from '@/features/auth/failure';
import { useSaveCurrency, type Currency } from './api';
import { currencyNamesSchema, currencySchema, type CurrencyForm, type CurrencyNames, type CurrencyValues } from './schema';

// The dialog form of S2-03 (ui-prompts 1.3): "عملة جديدة" or "تعديل عملة", the five fields in one
// column, "حفظ" first and "إلغاء". The code and the places are set at creation only (screens S2,
// point 5): an edit shows them locked and sends the three names. A refused field shows beside it
// (the code taken), any other refusal at the top of the dialog, which stays open with what was typed.
// Enter in a field saves; Escape and "إلغاء" close it, asking first when a field changed, and never
// while it saves. On a phone it takes the whole screen.

type Field = keyof CurrencyForm;
const FIELDS: Field[] = ['code', 'name_ar', 'name_en', 'symbol', 'decimal_places'];
const FORM_ID = 'currency-form';

export function CurrencyDialog({ currency, onClose, returnFocus }: { currency: Currency | undefined; onClose: () => void; returnFocus: () => HTMLElement | null }) {
  const { t } = useTranslation();
  const save = useSaveCurrency(currency?.id);
  const [leaving, setLeaving] = useState(false);
  // The dialog has no trigger: the focus goes back to whatever opened it ("عملة جديدة"), else the row.
  const [opener] = useState(() => (document.activeElement instanceof HTMLElement ? document.activeElement : null));
  const resolver = zodResolver(currency ? currencyNamesSchema(t) : currencySchema(t)) as unknown as Resolver<CurrencyForm, unknown, CurrencyValues | CurrencyNames>;
  const form = useForm<CurrencyForm, unknown, CurrencyValues | CurrencyNames>({
    resolver,
    defaultValues: {
      code: currency?.code ?? '',
      name_ar: currency?.name_ar ?? '',
      name_en: currency?.name_en ?? '',
      symbol: currency?.symbol ?? '',
      decimal_places: String(currency?.decimal_places ?? 2),
    },
  });
  const busy = save.isPending;
  // Read while rendering, so the form tracks it: a closing dialog with changes asks first.
  const dirty = form.formState.isDirty;
  // The first refused field takes the focus once the fieldset is enabled again.
  const [focusNext, setFocusNext] = useState<Field | null>(null);
  useEffect(() => {
    if (!busy && focusNext) form.setFocus(focusNext);
  }, [busy, focusNext, form]);

  const submit = form.handleSubmit((values) => {
    setFocusNext(null);
    save.mutate(values, {
      onSuccess: () => {
        toast.show({ message: t(currency ? 'currencies.form.saved' : 'currencies.form.added') });
        onClose();
      },
      onError: (error) => {
        if (!(error instanceof ApiError && error.status === 422)) return;
        const refused = FIELDS.filter((name) => error.errors[name]?.[0]);
        for (const name of refused) form.setError(name, { type: 'server', message: error.errors[name]?.[0] });
        setFocusNext(refused[0] ?? null);
      },
    });
  });

  const leave = () => {
    if (busy) return;
    if (dirty) setLeaving(true);
    else onClose();
  };

  // A 422 whose fields are all here shows beside them; anything else at the top.
  const error = save.error;
  const fieldRefusal = error instanceof ApiError && error.status === 422 && FIELDS.some((name) => error.errors[name]);
  const message = error && !fieldRefusal && <FailureAlert error={error} />;

  const input = (name: Field, { ltr = false, required = true, type = 'text', locked }: { ltr?: boolean; required?: boolean; type?: string; locked?: string } = {}) => (
    <FormField name={name} label={t(`currencies.form.${name}`)} required={required && locked === undefined} hint={locked !== undefined ? t('currencies.form.locked') : undefined} disabled={locked !== undefined}>
      {(props) => (
        <Input.Root hasError={props['aria-invalid']}>
          <Input.Wrapper>
            {locked !== undefined ? (
              // Set at creation and shown, not sent: an edit takes the three names only.
              <Input.Input {...props} value={locked} readOnly disabled dir={ltr ? 'ltr' : undefined} />
            ) : (
              <Input.Input {...props} {...form.register(name)} type={type} dir={ltr ? 'ltr' : undefined} autoComplete='off' inputMode={type === 'number' ? 'numeric' : undefined} />
            )}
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
            (opener?.isConnected ? opener : returnFocus())?.focus();
          }}
          // Clicking outside never drops what was typed.
          onInteractOutside={(event) => event.preventDefault()}
        >
          <Modal.Header title={t(currency ? 'currencies.form.editTitle' : 'currencies.form.newTitle')} />
          <FormProvider {...form}>
            <Modal.Body className='max-md:flex-1'>
              <form id={FORM_ID} noValidate className='flex flex-col gap-4' onSubmit={(event) => void submit(event)}>
                {message}
                <fieldset disabled={busy} className='contents'>
                  {input('code', { ltr: true, locked: currency?.code })}
                  {input('name_ar')}
                  {input('name_en', { ltr: true })}
                  {input('symbol')}
                  {input('decimal_places', { ltr: true, type: 'number', locked: currency && String(currency.decimal_places) })}
                </fieldset>
              </form>
            </Modal.Body>
          </FormProvider>
          {/* The main action first, at the start side, then "إلغاء". */}
          <Modal.Footer>
            <Button.Root type='submit' form={FORM_ID} variant='primary' mode='filled' size='small' className='w-full' disabled={busy} aria-busy={busy}>
              {busy ? t('currencies.form.saving') : t('currencies.form.save')}
            </Button.Root>
            <Button.Root type='button' variant='neutral' mode='stroke' size='small' className='w-full' onClick={leave} disabled={busy}>
              {t('currencies.form.cancel')}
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
