import { zodResolver } from '@hookform/resolvers/zod';
import { useEffect, useState, type KeyboardEvent } from 'react';
import { Controller, FormProvider, useForm } from 'react-hook-form';
import { useTranslation } from 'react-i18next';
import { useLocation, useNavigate, useParams, useSearchParams } from 'react-router';
import { FormField } from '@/components/shared/form-field';
import { FormFacts, FormPage, FormSection, type FormFact } from '@/components/shared/layout/form-page';
import { PageHeader } from '@/components/shared/page-header';
import { StateBlock } from '@/components/shared/state-block';
import { toast } from '@/components/shared/toast';
import * as Button from '@/components/ui/button';
import * as Input from '@/components/ui/input';
import * as Switch from '@/components/ui/switch';
import * as Textarea from '@/components/ui/textarea';
import { ApiError } from '@/lib/api';
import { formatMoney, type Money } from '@/lib/money';
import { ErrorPage } from '@/app/errors/ErrorPage';
import { useActiveCurrencies, type Currency } from '@/features/currencies/api';
import { FailureAlert } from '@/features/auth/failure';
import type { Side } from '../list/api';
import { AccountSection } from './AccountSection';
import { usePartner, useSavePartner, type PartnerRecord } from './api';
import { BASE_CURRENCY, partnerSchema, type PartnerForm, type PartnerValues } from './schema';

// S3-02 Party form (docs/screens/S3.md) on FormPage, after S1-09's pattern: the four sections, the
// message area (a 409 `partner_has_postings`, or the summary of a 422 that moves the focus to the first
// field in error), "حفظ" in the bottom bar on a phone. The two kind switches show and hide the account
// section's fields (AccountSection). On edit, the balances strip comes from the API as it is, and a party
// with booked lines keeps the accounts of its kinds (V-17). An edit goes back to the page that opened it; a
// new party to S3-01 on the kind's list, or, when the address carries a `returnTo` (a document form's "عميل جديد", PK-07 on), back there with the party in
// the history state (`{ partner: { id, code, name } }`, beside what that form left there) for its picker; "حفظ وإضافة آخر" empties the
// form and keeps the kinds. Ctrl+S saves, Enter in a text field saves, Escape is "إلغاء", which asks
// first when a field changed. "كشف حساب" joins with S3-18 (decision 151).

const FIELDS = [
  'code',
  'name',
  'is_customer',
  'is_supplier',
  'tax_number',
  'phone',
  'email',
  'address',
  'currency_id',
  'receivable_account_id',
  'payable_account_id',
  'credit_limit',
  'payment_terms_days',
  'notes',
] as const;
type Name = (typeof FIELDS)[number];
type Kind = 'customer' | 'supplier';

/** The document form to go back to: a path inside the app, never another site ("//host" or "/\host"). */
const inApp = (to: string | null) => (to && /^\/(?![/\\])/.test(to) ? to : null);

export function PartnerFormPage() {
  const { t } = useTranslation();
  const { id } = useParams();
  const partner = usePartner(id);
  const currencies = useActiveCurrencies();
  const failed = partner.error ?? currencies.error;
  // An edit waits for a fresh read, so a cached copy is never saved back over another user's change.
  const ready = currencies.data && (id === undefined || (partner.data && partner.isFetchedAfterMount));

  // A failed reload after the form opened keeps the form and what was typed.
  if (failed && !ready) {
    // Another company's party is a 404: the page of S1-14 in place of the form.
    return <ErrorPage error={failed} onRetry={() => void Promise.all([currencies.refetch(), id === undefined ? null : partner.refetch()])} retrying={currencies.isFetching || partner.isFetching} />;
  }
  if (!ready) {
    return (
      <div className='flex flex-col gap-4'>
        <PageHeader title={t(id === undefined ? 'partners.form.newTitle.all' : 'partners.form.editTitle')} />
        <StateBlock state='loading' shape='form' />
      </div>
    );
  }
  return <PartnerFormBody key={id ?? 'new'} partner={partner.data} currencies={currencies.data} />;
}

function PartnerFormBody({ partner, currencies }: { partner: PartnerRecord | undefined; currencies: Currency[] }) {
  const { t } = useTranslation();
  const navigate = useNavigate();
  const [address] = useSearchParams();
  const kind = (['customer', 'supplier'] as const).find((k) => k === address.get('kind')) ?? null;
  const returnTo = inApp(address.get('returnTo'));
  const save = useSavePartner(partner ? String(partner.id) : undefined);
  // The company's base currency is always active (decision 75); its places shape the credit limit.
  const base = currencies.find((c) => c.is_base) ?? {
    code: '',
    decimal_places: 2,
  };

  const form = useForm<PartnerForm, unknown, PartnerValues>({
    resolver: zodResolver(partnerSchema(t)),
    defaultValues: {
      code: partner?.code ?? '',
      name: partner?.name ?? '',
      is_customer: partner ? partner.is_customer : kind === 'customer',
      is_supplier: partner ? partner.is_supplier : kind === 'supplier',
      tax_number: partner?.tax_number ?? '',
      phone: partner?.phone ?? '',
      email: partner?.email ?? '',
      address: partner?.address ?? '',
      // The base currency's own id reads as «عملة الأساس», the option that stands for it.
      currency_id: partner?.currency && !currencies.some((c) => c.is_base && c.id === partner.currency?.id) ? String(partner.currency.id) : BASE_CURRENCY,
      receivable_account_id: partner?.receivable_account ? String(partner.receivable_account.id) : '',
      payable_account_id: partner?.payable_account ? String(partner.payable_account.id) : '',
      credit_limit: partner?.credit_limit ?? '',
      payment_terms_days: partner?.payment_terms_days === null || partner?.payment_terms_days === undefined ? '' : String(partner.payment_terms_days),
      notes: partner?.notes ?? '',
    },
  });
  // A save stays busy until the form has left, so a second Ctrl+S sends nothing.
  // The move waits for the render that takes the leave guard away, so a saved form never asks.
  const [leaving, setLeaving] = useState<{ to: string | -1; state?: unknown } | null>(null);
  const busy = save.isPending || leaving !== null;
  useEffect(() => {
    if (leaving) void (leaving.to === -1 ? navigate(-1) : navigate(leaving.to, { state: leaving.state }));
  }, [leaving, navigate]);

  // An empty form opens on the code (part 4); a refused field takes the focus once the fieldset is enabled again.
  const [focusNext, setFocusNext] = useState<Name | null>(partner ? null : 'code');
  useEffect(() => {
    if (!busy && focusNext) form.setFocus(focusNext);
  }, [busy, focusNext, form]);

  // The list the form goes back to: the kind it was opened for, or the saved party's only kind.
  const listOf = (saved: { is_customer: boolean; is_supplier: boolean } | undefined): string => {
    const back: Kind | null = kind ?? (saved && saved.is_customer !== saved.is_supplier ? (saved.is_customer ? 'customer' : 'supplier') : null);
    return back ? `/partners?kind=${back}` : '/partners';
  };

  // An edit goes back to the page that opened it (S3-01 with its kind and filters, the audit log), or,
  // opened by its address, to the list of its kind.
  const { key, state } = useLocation();
  const opened = key !== 'default';
  // What the document form left with its link (its typed values): handed back as it came (point 35 of the package's Arabic summary).
  const held = state as Record<string, unknown> | null;
  const back: { to: string | -1 } = { to: opened ? -1 : listOf(partner) };

  // "حفظ" leaves; "حفظ وإضافة آخر" (`stay`) keeps the form for the next party.
  const submit = (stay: boolean) =>
    form.handleSubmit((values) => {
      setFocusNext(null);
      save.mutate(values, {
        onSuccess: (saved) => {
          toast.show({
            message: t(partner ? 'partners.form.saved' : 'partners.form.added', { name: saved.name }),
          });
          if (stay) {
            const kept = form.getValues();
            form.reset({
              ...form.formState.defaultValues,
              is_customer: kept.is_customer,
              is_supplier: kept.is_supplier,
            } as PartnerForm);
            setFocusNext('code');
            return;
          }
          setLeaving(partner ? back : returnTo ? { to: returnTo, state: { ...held, partner: { id: saved.id, code: saved.code, name: saved.name } } } : { to: listOf(saved) });
        },
        onError: (error) => {
          if (!(error instanceof ApiError && error.status === 422)) return;
          const refused = FIELDS.filter((name) => error.errors[name]?.[0]);
          for (const name of refused)
            form.setError(name, {
              type: 'server',
              message: error.errors[name]?.[0],
            });
          setFocusNext(refused[0] ?? null);
        },
      });
    });

  // A changed form asks first: FormPage's guard (decision 93).
  const leave = () => void (partner ? (back.to === -1 ? navigate(-1) : navigate(back.to)) : returnTo ? navigate(returnTo, { state: held }) : navigate(listOf(undefined)));

  const onKeyDown = (event: KeyboardEvent<HTMLFormElement>) => {
    // An open select's list and the dialogs sit outside the form in the page, and a picker takes its
    // own Escape while its list is open: their keys stay theirs.
    if (!event.currentTarget.contains(event.target as Node) || event.defaultPrevented) return;
    if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's') {
      event.preventDefault();
      if (!busy) void submit(false)();
      return;
    }
    if (event.key === 'Escape' && !busy) {
      event.preventDefault();
      leave();
    }
  };

  const invalid = Object.keys(form.formState.errors).length > 0;
  // A 422 said beside its fields leaves with their corrections; any other refusal (409 `partner_has_postings`) stays at the top.
  const placed = save.error instanceof ApiError && save.error.status === 422 && FIELDS.some((name) => save.error instanceof ApiError && save.error.errors[name]);
  const message = invalid ? <FailureAlert error={null}>{t('partners.form.summary')}</FailureAlert> : save.error && !placed && <FailureAlert error={save.error} />;

  const text = (name: 'code' | 'name' | 'phone' | 'email' | 'tax_number', extra: { ltr?: boolean; required?: boolean; type?: string } = {}) => (
    <FormField name={name} label={t(`partners.form.${name}`)} required={extra.required}>
      {(props) => (
        <Input.Root hasError={props['aria-invalid']}>
          <Input.Wrapper>
            <Input.Input {...props} {...form.register(name)} type={extra.type ?? 'text'} dir={extra.ltr ? 'ltr' : undefined} autoComplete='off' />
          </Input.Wrapper>
        </Input.Root>
      )}
    </FormField>
  );

  const area = (name: 'address' | 'notes', hint?: string) => (
    <FormField name={name} label={t(`partners.form.${name}`)} hint={hint}>
      {(props) => <Textarea.Root simple {...props} {...form.register(name)} rows={3} hasError={props['aria-invalid']} />}
    </FormField>
  );

  const toggle = (name: 'is_customer' | 'is_supplier') => (
    <FormField name={name} label={t(`partners.form.${name}`)}>
      {(props) => (
        <Controller
          name={name}
          control={form.control}
          render={({ field: { ref, value, onChange, onBlur } }) => (
            <Switch.Root
              {...props}
              ref={ref}
              checked={value}
              onCheckedChange={(on) => {
                // A new choice drops the kind's refusal (the form checks fields on save only).
                form.clearErrors(['is_customer', 'is_supplier']);
                onChange(on);
              }}
              onBlur={onBlur}
              disabled={busy}
            />
          )}
        />
      )}
    </FormField>
  );

  const title = partner ? `${partner.code} ${partner.name}` : t(`partners.form.newTitle.${kind ?? 'all'}`);

  return (
    <FormPage
      header={<PageHeader title={title} unsaved={form.formState.isDirty} autoFocus={Boolean(partner)} />}
      leaveGuard={form.formState.isDirty && !busy}
      main={
        <Button.Root type='submit' variant='primary' mode='filled' size='small' disabled={busy} aria-busy={busy}>
          {busy ? t('partners.form.saving') : t('partners.form.save')}
        </Button.Root>
      }
      actions={
        <>
          <Button.Root type='button' variant='neutral' mode='stroke' size='small' onClick={leave} disabled={busy}>
            {t('partners.form.cancel')}
          </Button.Root>
          {!partner && (
            <Button.Root type='button' variant='primary' mode='stroke' size='small' disabled={busy} onClick={() => void submit(true)()}>
              {t('partners.form.saveAnother')}
            </Button.Root>
          )}
        </>
      }
      message={message}
      onSubmit={(event) => void submit(false)(event)}
      onKeyDown={onKeyDown}
    >
      <FormProvider {...form}>
        {partner && <Balances partner={partner} base={base} />}
        <fieldset disabled={busy} className='contents'>
          <FormSection title={t('partners.form.details')}>
            {text('code', { ltr: true, required: true })}
            {text('name', { required: true })}
            <div className='flex flex-wrap gap-x-10 gap-y-4'>
              {toggle('is_customer')}
              {toggle('is_supplier')}
            </div>
          </FormSection>
          <FormSection title={t('partners.form.contact')}>
            {text('phone', { ltr: true, type: 'tel' })}
            {text('email', { ltr: true, type: 'email' })}
            {area('address', t('partners.form.printedHint'))}
            {text('tax_number', { ltr: true })}
          </FormSection>
          <AccountSection partner={partner} currencies={currencies} base={base} busy={busy} />
          <FormSection title={t('partners.form.notesSection')}>{area('notes')}</FormSection>
        </fieldset>
      </FormProvider>
    </FormPage>
  );
}

/** The strip of part 1.7: the party's balances in the base currency as of today, with their sides, as the API gives them. */
function Balances({ partner, base }: { partner: PartnerRecord; base: { code: string; decimal_places: number } }) {
  const { t } = useTranslation();
  // Each kind's balance with its code, left to right, then its side (none at zero), as S3-01's columns name it.
  const kind = (on: boolean, balance: Money | null, side: Side | null, name: 'receivable' | 'payable'): FormFact[] =>
    !on || balance === null
      ? []
      : [
          {
            label: t(`partners.list.${name}`),
            value: (
              <>
                <bdi dir='ltr'>{`${formatMoney(balance, base.decimal_places)} ${base.code}`}</bdi>
                {side && <span>{t(`partners.list.side.${side}`)}</span>}
              </>
            ),
          },
        ];
  const facts = [...kind(partner.is_customer, partner.receivable_balance, partner.receivable_side, 'receivable'), ...kind(partner.is_supplier, partner.payable_balance, partner.payable_side, 'payable')];
  if (facts.length === 0) return null;
  return (
    <FormSection title={t('partners.form.balances')}>
      <FormFacts facts={facts} />
    </FormSection>
  );
}
