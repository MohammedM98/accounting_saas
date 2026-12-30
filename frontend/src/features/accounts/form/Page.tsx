import { zodResolver } from '@hookform/resolvers/zod';
import { useQueryClient } from '@tanstack/react-query';
import { useEffect, useState, type KeyboardEvent } from 'react';
import { Controller, FormProvider, useForm, useWatch } from 'react-hook-form';
import { useTranslation } from 'react-i18next';
import { useLocation, useNavigate, useParams, useSearchParams } from 'react-router';
import { EntityPicker } from '@/components/shared/entity-picker';
import { FormField } from '@/components/shared/form-field';
import { FormPage, FormSection } from '@/components/shared/layout/form-page';
import { PageHeader } from '@/components/shared/page-header';
import { StateBlock } from '@/components/shared/state-block';
import { toast } from '@/components/shared/toast';
import * as Badge from '@/components/ui/badge';
import * as Button from '@/components/ui/button';
import * as Input from '@/components/ui/input';
import * as Select from '@/components/ui/select';
import * as Switch from '@/components/ui/switch';
import { ApiError } from '@/lib/api';
import { ErrorPage } from '@/app/errors/ErrorPage';
import { FailureAlert } from '@/features/auth/failure';
import type { Reveal } from '../tree/api';
import { useActiveCurrencies, type CurrencyOption } from '@/features/currencies/api';
import { parentsOf, useAccount, useSaveAccount, type AccountRecord } from './api';
import { accountSchema, ANY_CURRENCY, natureOf, takesCurrency, TYPES, type AccountForm, type AccountValues } from './schema';

// S2-02 Account form (docs/screens/S2.md) on FormPage, after S1-09's pattern: the three sections, the
// message area (a refusal of the server, or the summary of a 422 that moves the focus to the first field
// in error), "حفظ" in the bottom bar on a phone. The parent picker lists groups; a parent sets the type
// and locks it, and the type sets the nature. The currency select (decision 88) shows for assets and
// liabilities, or while an account keeps a currency its type does not take, so it can be cleared (V-03).
// A system account keeps its type, nature and group flag (PK-04-P3-03). A save goes back to S2-01 with the
// account's parents open and the account marked; "حفظ وإضافة آخر" empties the form and keeps the parent
// and type. Ctrl+S saves, Enter in a text field saves, Escape is "إلغاء", which asks first when a field
// changed and goes back to the S2-01 entry that opened the form, filters and all. A group with children
// keeps its type and group flag, as the server holds it (account_has_children). An account with a booked
// line (`has_postings`, V-03) keeps its type, group flag, nature and currency, and its parent picker offers
// only groups of its type; the server refuses a change with account_has_postings, said at the top.

const FIELDS = ['parent_id', 'type', 'code', 'name_ar', 'name_en', 'is_group', 'normal_balance', 'currency_id'] as const;
type Name = (typeof FIELDS)[number];

/** The parent as the picker shows it; a row of the list also carries its type. */
type ParentOption = { id: number; code: string; name_ar: string; type?: string };

export function AccountFormPage() {
  const { t } = useTranslation();
  const { id } = useParams();
  const [address] = useSearchParams();
  // `/accounts/new?parent_id=` opens under that group (S2-01's "إضافة حساب فرعي").
  const parentId = id === undefined ? address.get('parent_id') : null;
  const account = useAccount(id);
  const parent = useAccount(parentId);
  const currencies = useActiveCurrencies();
  const failed = account.error ?? parent.error ?? currencies.error;
  // An edit waits for a fresh read, so a cached copy is never saved back over another user's change.
  const ready = currencies.data && (!parentId || parent.data) && (id === undefined || (account.data && account.isFetchedAfterMount));

  // A failed reload after the form opened keeps the form and what was typed.
  if (failed && !ready) {
    // Another company's account, or parent, is a 404: the page of S1-14 in place of the form.
    return (
      <ErrorPage
        error={failed}
        onRetry={() => void Promise.all([currencies.refetch(), parentId ? parent.refetch() : null, id === undefined ? null : account.refetch()])}
        retrying={currencies.isFetching || parent.isFetching || account.isFetching}
      />
    );
  }
  if (!ready) {
    return (
      <div className='flex flex-col gap-4'>
        <PageHeader title={t(id === undefined ? 'accounts.form.newTitle' : 'accounts.form.editTitle')} />
        <StateBlock state='loading' shape='form' />
      </div>
    );
  }
  return <AccountFormBody key={id ?? `new-${parentId ?? ''}`} account={account.data} parent={parent.data} currencies={currencies.data} />;
}

function AccountFormBody({ account, parent: given, currencies }: { account: AccountRecord | undefined; parent: AccountRecord | undefined; currencies: CurrencyOption[] }) {
  const { t } = useTranslation();
  const navigate = useNavigate();
  const fromTree = (useLocation().state as { fromTree?: boolean } | null)?.fromTree === true;
  const queryClient = useQueryClient();
  const save = useSaveAccount(account ? String(account.id) : undefined);
  const system = account?.system_key ?? null;
  // A system account, or a group with children, keeps its type and group flag; a system one its nature too.
  const keepsShape = system !== null || (account?.children_count ?? 0) > 0;
  // A booked line fixes the nature: type, group flag, normal balance and currency (V-03).
  const posted = account?.has_postings === true;

  // The parent the picker shows: the account's own, the one the address names, then the one picked.
  const [parent, setParent] = useState<ParentOption | null>(account ? account.parent : (given ?? null));
  const type = account?.type ?? given?.type ?? '';
  const form = useForm<AccountForm, unknown, AccountValues>({
    resolver: zodResolver(accountSchema(t)),
    defaultValues: {
      parent_id: String(account ? (account.parent_id ?? '') : (given?.id ?? '')),
      type,
      code: account?.code ?? '',
      name_ar: account?.name_ar ?? '',
      name_en: account?.name_en ?? '',
      is_group: account?.is_group ?? false,
      normal_balance: account?.normal_balance ?? (type && natureOf(type)),
      currency_id: account?.currency ? String(account.currency.id) : ANY_CURRENCY,
    },
  });
  const [chosenType, currency, parentValue] = useWatch({ control: form.control, name: ['type', 'currency_id', 'parent_id'] });
  // A save stays busy until the form has left for S2-01, so a second Ctrl+S sends nothing.
  const [returning, setReturning] = useState(false);
  const busy = save.isPending || returning;
  // Left from an effect, which runs only while the form is still on the screen: a user who opened
  // another one while the parents were read stays there.
  const [leaving, setLeaving] = useState<{ to: string; reveal: Reveal } | null>(null);
  useEffect(() => {
    if (leaving) void navigate(leaving.to, { state: { reveal: leaving.reveal } });
  }, [leaving, navigate]);

  // An empty form opens on the code, or on the parent when the address names none (part 4); a refused
  // field takes the focus once the fieldset is enabled again.
  const [focusNext, setFocusNext] = useState<Name | null>(account ? null : given ? 'code' : 'parent_id');
  useEffect(() => {
    if (!busy && focusNext) form.setFocus(focusNext);
  }, [busy, focusNext, form]);

  // A type sets its nature (part 2); a type that takes no currency drops the one chosen (V-03).
  const setType = (next: string) => {
    form.setValue('type', next, { shouldDirty: true, shouldValidate: form.formState.isSubmitted });
    if (!system) form.setValue('normal_balance', natureOf(next), { shouldDirty: true });
    if (!takesCurrency(next)) form.setValue('currency_id', ANY_CURRENCY, { shouldDirty: true });
  };

  // "حفظ" goes back to S2-01; "حفظ وإضافة آخر" (`stay`) keeps the form for the next account.
  const submit = (stay: boolean) =>
    form.handleSubmit((values) => {
      setFocusNext(null);
      if (account && values.parent_id === account.id) return refuseSelf();
      save.mutate(values, {
        onSuccess: async (saved) => {
          toast.show({ message: t(account ? 'accounts.form.saved' : 'accounts.form.added', { name: saved.name_ar }) });
          if (stay) {
            // The next account goes under the same parent, with the same type.
            const kept = form.getValues();
            form.reset({ parent_id: kept.parent_id, type: kept.type, code: '', name_ar: '', name_en: '', is_group: false, normal_balance: natureOf(kept.type), currency_id: ANY_CURRENCY });
            setFocusNext('code');
            return;
          }
          setReturning(true);
          const parents = await parentsOf(queryClient, saved);
          // The tree opens on "نشط"; a switched-off account, or one under a switched-off group, under "الكل".
          setLeaving({
            to: `/accounts?${new URLSearchParams({ 'filter[is_active]': saved.is_active && !parents.switchedOff ? '1' : '' })}`,
            reveal: { open: parents.ids, mark: String(saved.id) },
          });
        },
        onError: (error) => {
          if (!(error instanceof ApiError && error.status === 422)) return;
          const refused = FIELDS.filter((name) => error.errors[name]?.[0]);
          for (const name of refused) form.setError(name, { type: 'server', message: error.errors[name]?.[0] });
          // The focus goes to the first refused field it can reach; a locked one is said in the summary.
          setFocusNext(refused.find((name) => !locked[name]) ?? null);
        },
      });
    });

  // Back to the S2-01 entry that opened the form, with its filters, or to S2-01 when the form was opened another way.
  // A changed form asks first: FormPage's guard (decision 93).
  const leave = () => void (fromTree ? navigate(-1) : navigate('/accounts'));

  const refuseSelf = () => {
    form.setError('parent_id', { type: 'self', message: t('accounts.form.parentSelf') });
    form.setFocus('parent_id');
  };

  const onKeyDown = (event: KeyboardEvent<HTMLFormElement>) => {
    // An open select's list and the dialogs sit outside the form in the page, and the parent picker
    // takes its own Escape while its list is open: their keys stay theirs.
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
  // A refusal on a field the form does not hold (a system account's `system_key`) says its own message.
  const stray = save.error instanceof ApiError ? Object.entries(save.error.errors).find(([name]) => !(FIELDS as readonly string[]).includes(name))?.[1][0] : undefined;
  // A 422 said beside its fields leaves with their corrections; any other refusal stays until the next save.
  const placed = save.error instanceof ApiError && save.error.status === 422 && !stray && FIELDS.some((name) => save.error instanceof ApiError && save.error.errors[name]);
  const message = invalid ? <FailureAlert error={null}>{t('accounts.form.summary')}</FailureAlert> : save.error && !placed && <FailureAlert error={save.error}>{stray}</FailureAlert>;

  const text = (name: 'code' | 'name_ar' | 'name_en', extra: { ltr?: boolean; required?: boolean } = {}) => (
    <FormField name={name} label={t(`accounts.form.${name}`)} required={extra.required}>
      {(props) => (
        <Input.Root hasError={props['aria-invalid']}>
          <Input.Wrapper>
            <Input.Input {...props} {...form.register(name)} type='text' dir={extra.ltr ? 'ltr' : undefined} autoComplete='off' />
          </Input.Wrapper>
        </Input.Root>
      )}
    </FormField>
  );

  const choice = (name: 'type' | 'normal_balance' | 'currency_id', options: [string, string][], extra: { disabled?: boolean; hint?: string; required?: boolean; onChange?: (value: string) => void }) => (
    // A field locked by a rule keeps its label, hint and value readable (owner point): only the control is shut.
    <FormField name={name} label={t(`accounts.form.${name}`)} hint={extra.hint} required={extra.required}>
      {({ id, 'aria-describedby': describedBy, 'aria-invalid': ariaInvalid }) => (
        <Controller
          name={name}
          control={form.control}
          render={({ field }) => (
            <Select.Root value={field.value} onValueChange={extra.onChange ?? field.onChange} disabled={extra.disabled || busy} hasError={ariaInvalid}>
              <Select.Trigger ref={field.ref} id={id} aria-describedby={describedBy} aria-invalid={ariaInvalid} onBlur={field.onBlur}>
                <Select.Value placeholder={t('accounts.form.choose')} />
              </Select.Trigger>
              <Select.Content>
                {options.map(([value, label]) => (
                  <Select.Item key={value} value={value}>
                    {label}
                  </Select.Item>
                ))}
              </Select.Content>
            </Select.Root>
          )}
        />
      )}
    </FormField>
  );

  // The active currencies, and the account's own one when it was switched off since (decision 88).
  const own = account?.currency;
  const currencyOptions: [string, string][] = [
    [ANY_CURRENCY, t('accounts.form.anyCurrency')],
    ...currencies.map((c): [string, string] => [String(c.id), `${c.code} — ${c.name_ar}`]),
    ...(own && !currencies.some((c) => c.id === own.id) ? [[String(own.id), own.code] as [string, string]] : []),
  ];
  const typeLocked = Boolean(parentValue) || keepsShape || posted;
  const natureLocked = system !== null || posted;
  const locked: Partial<Record<Name, boolean>> = { type: typeLocked, is_group: keepsShape || posted, normal_balance: natureLocked, currency_id: posted };

  return (
    <>
      <FormPage
        header={
          <PageHeader
            title={account ? `${account.code} ${account.name_ar}` : t('accounts.form.newTitle')}
            status={
              system && (
                <Badge.Root variant='lighter' color='blue' size='medium'>
                  {t('accounts.tree.system')}
                </Badge.Root>
              )
            }
            line={system ? t('accounts.form.systemKey', { name: t(`accounts.systemKeys.${system}`, { defaultValue: system }) }) : undefined}
            unsaved={form.formState.isDirty}
            autoFocus={Boolean(account)}
          />
        }
        leaveGuard={form.formState.isDirty && !busy}
        main={
          <Button.Root type='submit' variant='primary' mode='filled' size='small' disabled={busy} aria-busy={busy}>
            {busy ? t('accounts.form.saving') : t('accounts.form.save')}
          </Button.Root>
        }
        actions={
          <>
            <Button.Root type='button' variant='neutral' mode='stroke' size='small' onClick={leave} disabled={busy}>
              {t('accounts.form.cancel')}
            </Button.Root>
            {!account && (
              <Button.Root type='button' variant='primary' mode='stroke' size='small' disabled={busy} onClick={() => void submit(true)()}>
                {t('accounts.form.saveAnother')}
              </Button.Root>
            )}
          </>
        }
        message={message}
        onSubmit={(event) => void submit(false)(event)}
        onKeyDown={onKeyDown}
      >
        <FormProvider {...form}>
          <fieldset disabled={busy} className='contents'>
            <FormSection title={t('accounts.form.place')}>
              <FormField name='parent_id' label={t('accounts.form.parent_id')} hint={t('accounts.form.parentHint')}>
                {(props) => (
                  <Controller
                    name='parent_id'
                    control={form.control}
                    render={({ field }) => (
                      // The picker has no ref of its own: the form focuses its box through this one.
                      <div ref={(element) => field.ref({ focus: () => element?.querySelector('input')?.focus() })}>
                        <EntityPicker<ParentOption>
                          {...props}
                          endpoint='/api/v1/accounts'
                          // A system account keeps its type, so only groups of that type can hold it.
                          params={{ 'filter[is_group]': '1', ...((keepsShape || posted) && account ? { 'filter[type]': account.type } : {}) }}
                          value={field.value || null}
                          selected={parent}
                          display={{ code: 'code', name: 'name_ar' }}
                          disabled={busy}
                          onChange={(picked) => {
                            // A new pick drops the last one's refusal (the form checks fields on save only).
                            form.clearErrors('parent_id');
                            setParent(picked);
                            field.onChange(picked ? String(picked.id) : '');
                            // An account is never its own parent; its own groups below are the server's check (invalid_parent).
                            if (account && picked?.id === account.id) return refuseSelf();
                            if (picked?.type && picked.type !== form.getValues('type')) setType(picked.type);
                          }}
                        />
                      </div>
                    )}
                  />
                )}
              </FormField>
              {choice(
                'type',
                TYPES.map((value) => [value, t(`accounts.types.${value}`)]),
                { required: true, disabled: typeLocked, hint: !system && parentValue ? t('accounts.form.typeFromParent') : undefined, onChange: setType },
              )}
            </FormSection>
            <FormSection title={t('accounts.form.details')}>
              {text('code', { ltr: true, required: true })}
              {text('name_ar', { required: true })}
              {text('name_en', { ltr: true })}
            </FormSection>
            <FormSection
              title={t('accounts.form.nature')}
              line={system ? t('accounts.form.systemLocked') : posted ? t('accounts.form.postingsLocked') : keepsShape ? t('accounts.form.childrenLocked') : undefined}
            >
              <FormField name='is_group' label={t('accounts.form.is_group')} hint={t('accounts.form.groupHint')}>
                {(props) => (
                  <Controller
                    name='is_group'
                    control={form.control}
                    render={({ field: { ref, value, onChange, onBlur } }) => <Switch.Root {...props} ref={ref} checked={value} onCheckedChange={onChange} onBlur={onBlur} disabled={keepsShape || posted || busy} />}
                  />
                )}
              </FormField>
              {choice(
                'normal_balance',
                [
                  ['debit', t('accounts.form.debit')],
                  ['credit', t('accounts.form.credit')],
                ],
                { required: true, disabled: natureLocked },
              )}
              {(takesCurrency(chosenType) || currency !== ANY_CURRENCY) && choice('currency_id', currencyOptions, { disabled: posted, hint: t('accounts.form.currencyHint') })}
            </FormSection>
          </fieldset>
        </FormProvider>
      </FormPage>
    </>
  );
}
