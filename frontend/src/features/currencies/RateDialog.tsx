import { zodResolver } from '@hookform/resolvers/zod';
import { useEffect, useState } from 'react';
import { Controller, FormProvider, useForm } from 'react-hook-form';
import { useTranslation } from 'react-i18next';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { DateInput } from '@/components/shared/date-input';
import { FormField } from '@/components/shared/form-field';
import { toast } from '@/components/shared/toast';
import * as Button from '@/components/ui/button';
import * as Input from '@/components/ui/input';
import * as Modal from '@/components/ui/modal';
import { ApiError } from '@/lib/api';
import { lastDays } from '@/lib/date';
import { useMe } from '@/lib/permissions';
import { FailureAlert } from '@/features/auth/failure';
import { useSaveRate, type Currency, type Rate } from './api';
import { rateSchema, type RateForm, type RateValues } from './schema';

// The dialog form of a rate (S2-03): "سعر جديد" opens on today, in the company's time zone, and on the
// currency's latest rate; "تعديل سعر" on the rate's own date and value. The rate is typed and sent as a
// string, read left to right, under the help line of conventions C2 (one unit of this currency is this
// many of the base currency). `rate_invalid` and `rate_date_taken` show beside their fields; the dialog
// keeps what was typed. It closes as the currency dialog does, asking first when a field changed.

type Field = keyof RateForm;
const FIELDS: Field[] = ['rate_date', 'rate'];
const FORM_ID = 'rate-form';

export function RateDialog({ currency, rate, onClose, returnFocus }: { currency: Currency; rate: Rate | undefined; onClose: () => void; returnFocus: () => HTMLElement | null }) {
  const { t } = useTranslation();
  const me = useMe();
  const save = useSaveRate(currency.id, rate?.id);
  const [leaving, setLeaving] = useState(false);
  const [opener] = useState(() => (document.activeElement instanceof HTMLElement ? document.activeElement : null));
  const company = me.data?.company;
  const form = useForm<RateForm, unknown, RateValues>({
    resolver: zodResolver(rateSchema(t)),
    defaultValues: {
      rate_date: rate?.rate_date ?? (company ? lastDays(1, company.timezone).to : ''),
      rate: rate?.rate ?? currency.latest_rate ?? '',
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
        toast.show({ message: t(rate ? 'currencies.rate.saved' : 'currencies.rate.added') });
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

  const error = save.error;
  const fieldRefusal = error instanceof ApiError && error.status === 422 && FIELDS.some((name) => error.errors[name]);
  const message = error && !fieldRefusal && <FailureAlert error={error} />;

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
          <Modal.Header title={t(rate ? 'currencies.rate.editTitle' : 'currencies.rate.newTitle')} />
          <FormProvider {...form}>
            <Modal.Body className='max-md:flex-1'>
              <form id={FORM_ID} noValidate className='flex flex-col gap-4' onSubmit={(event) => void submit(event)}>
                {message}
                <fieldset disabled={busy} className='contents'>
                  <FormField name='rate_date' label={t('currencies.rate.date')} required>
                    {({ required, ...props }) => (
                      <Controller
                        control={form.control}
                        name='rate_date'
                        render={({ field: { ref, value, onChange, onBlur } }) => <DateInput {...props} ref={ref} value={value} onChange={onChange} onBlur={onBlur} aria-required={required} />}
                      />
                    )}
                  </FormField>
                  <FormField
                    name='rate'
                    label={t('currencies.rate.rate')}
                    required
                    hint={t('currencies.rate.help', { code: currency.code, base: company?.base_currency_code ?? '' })}
                  >
                    {(props) => (
                      <Input.Root hasError={props['aria-invalid']}>
                        <Input.Wrapper>
                          <Input.Input {...props} {...form.register('rate')} type='text' dir='ltr' inputMode='decimal' autoComplete='off' />
                        </Input.Wrapper>
                      </Input.Root>
                    )}
                  </FormField>
                </fieldset>
              </form>
            </Modal.Body>
          </FormProvider>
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
