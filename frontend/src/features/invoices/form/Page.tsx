import { zodResolver } from '@hookform/resolvers/zod';
import { RiDeleteBinLine } from '@remixicon/react';
import { useEffect, useState } from 'react';
import { FormProvider, useForm } from 'react-hook-form';
import { useTranslation } from 'react-i18next';
import { Navigate, useLocation, useNavigate, useParams, useSearchParams } from 'react-router';
import { useShellDefaults } from '@/app/layout/AppShell';
import { ErrorPage } from '@/app/errors/ErrorPage';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { FormField } from '@/components/shared/form-field';
import { DocumentFormPage } from '@/components/shared/layout/document-form-page';
import { HeaderMenu, PageHeader } from '@/components/shared/page-header';
import { StateBlock } from '@/components/shared/state-block';
import { StatusBadge } from '@/components/shared/status-badge';
import { toast } from '@/components/shared/toast';
import * as Button from '@/components/ui/button';
import * as Textarea from '@/components/ui/textarea';
import { ApiError, refusal as refusalText } from '@/lib/api';
import { lastDays } from '@/lib/date';
import { useCan, useMe } from '@/lib/permissions';
import { FailureAlert, RefusalAlert } from '@/features/auth/failure';
import { proposedBranch, useActiveBranches, type Branch } from '@/features/branches/api';
import { useActiveCurrencies, type Currency } from '@/features/currencies/api';
import { findSaved, unanswered, useApproveInvoice, useDeleteDraft, useInvoice, useSaveInvoice, type Invoice } from './api';
import { ApproveDialog } from './ApproveDialog';
import { useBrought } from './brought';
import { InvoiceHeader } from './Header';
import { InvoiceLines } from './Lines';
import { invoiceSchema, newLine, samePayload, toForm, toPayload, type InvoiceForm, type InvoicePartner, type InvoicePayload } from './schema';

// S3-06 Sales invoice form, part 1 (docs/screens/S3.md, PK-07-P4-02) on DocumentFormPage like S2-06: the
// header (`Header.tsx`), the lines (`Lines.tsx`), the notes, "حفظ كمسودة" (POST, then the edit route; PUT on
// a draft), "حذف المسودة", and "اعتماد": a new or changed draft is saved first, a refused save stops there,
// then the confirmation and the approval. There is one draft whatever happens on the way: a `POST` that got no
// answer is looked for on the server before another is sent, and a refused approval leaves the saved
// draft on the form. An invoice that is no draft any more, whoever approved it, opens S3-09. "عميل جديد" leaves
// the typed values in the history, for S3-02 to hand back (point 35 of the package's Arabic summary). No total is shown until
// PK-07-P4-03 brings the server's preview; nothing is calculated here.

const HEADER = ['partner_id', 'invoice_date', 'due_date', 'branch_id', 'currency_id', 'exchange_rate', 'prices_include_tax', 'notes'] as const;
const ITEM = /^items\.(\d+)\.(\w+)$/;
/** The line fields the form shows; a refusal of any other is said at the top with its line. */
const SHOWN = ['description', 'account_id', 'quantity', 'unit_price'];

/**
 * What the history brings: the approval asked on a new invoice, or the typed values that "عميل جديد" kept, with
 * the new customer, or that were left of a draft someone else deleted. `name` is the values' own, see `SAVED`.
 */
type Arrival = { approve?: true; kept?: InvoiceForm; lost?: InvoicePayload[]; name?: string; gone?: true; partner?: InvoicePartner } | null;

/** The kept values saved since, by name: the back button reaches their place in the history and must not bring them back as unsaved. */
const SAVED = 'invoice-form.saved';
const newName = () => String(Date.now());
const savedNames = () => (sessionStorage.getItem(SAVED) ?? '').split(' ');

export function InvoiceFormPage() {
  const { t } = useTranslation();
  const { id } = useParams();
  const invoice = useInvoice(id);
  const currencies = useActiveCurrencies();
  const branches = useActiveBranches();
  const me = useMe();
  // The form was shown, so a draft that stops being one is news to its user.
  const [opened, setOpened] = useState<string | null>(null);
  const shown = opened === (id ?? 'new');
  const failed = invoice.error ?? currencies.error ?? branches.error;
  // An edit waits for a fresh read that succeeded, even after its own save: a cached copy is never saved back.
  const ready = currencies.data && branches.data && me.data && (id === undefined || (invoice.data && invoice.isFetchedAfterMount && (shown || !invoice.isError)));

  if (invoice.data && invoice.data.type !== 'sales') return <ErrorPage variant='not_found' />;
  if (invoice.data && invoice.data.status !== 'draft') return <Booked invoice={invoice.data} shown={shown} userId={me.data?.user.id} />;
  if (failed && !ready) {
    return (
      <ErrorPage
        error={failed}
        onRetry={() => void Promise.all([currencies.refetch(), branches.refetch(), id === undefined ? null : invoice.refetch()])}
        retrying={currencies.isFetching || branches.isFetching || invoice.isFetching}
      />
    );
  }
  if (!ready) {
    return (
      <div className='flex flex-col gap-4'>
        <PageHeader title={t(id === undefined ? 'invoices.form.newTitle' : 'invoices.form.title')} />
        <StateBlock state='loading' shape='document' />
      </div>
    );
  }
  if (!shown) setOpened(id ?? 'new');
  return <InvoiceFormBody key={id ?? 'new'} invoice={id === undefined ? undefined : invoice.data} currencies={currencies.data} branches={branches.data} reread={invoice.refetch} />;
}

/** An invoice that is no draft (V-24): S3-09, with a word when its form was open. */
function Booked({ invoice, shown, userId }: { invoice: Invoice; shown: boolean; userId: number | undefined }) {
  const { t } = useTranslation();
  const [{ number, name, other }] = useState({ number: invoice.number, name: invoice.approved_by?.name, other: invoice.approved_by?.id !== userId });
  useEffect(() => {
    if (!shown) return;
    toast.show(other ? { message: t('invoices.form.approvedMeanwhile', { number, name }), tone: 'warning' } : { message: t('invoices.form.approved', { number }) });
  }, [shown, other, number, name, t]);
  return <Navigate replace to={`/invoices/${invoice.id}`} />;
}

type BodyProps = { invoice: Invoice | undefined; currencies: Currency[]; branches: Branch[]; reread: () => Promise<{ data: Invoice | undefined; error: unknown }> };

function InvoiceFormBody({ invoice, currencies, branches, reread }: BodyProps) {
  const { t } = useTranslation();
  const navigate = useNavigate();
  const { pathname, state } = useLocation();
  const brings = state as Arrival;
  const arrival = brings?.name && savedNames().includes(brings.name) ? null : brings;
  const [address] = useSearchParams();
  const can = useCan();
  const me = useMe().data;
  const shell = useShellDefaults();
  const base = currencies.find((currency) => currency.is_base);
  const save = useSaveInvoice();
  const approve = useApproveInvoice();
  const remove = useDeleteDraft();

  const form = useForm<InvoiceForm>({
    resolver: zodResolver(invoiceSchema(t, base?.id)),
    // The focus after a refusal is DocumentFormPage's: the lines' cells are not React Hook Form's to focus.
    shouldFocusError: false,
    defaultValues: invoice
      ? toForm(invoice)
      : {
          // The customer of the address (S3-01's row menu); its name is the picker's to read.
          partner_id: /^[1-9]\d*$/.test(address.get('partner_id') ?? '') ? Number(address.get('partner_id')) : null,
          partner: null,
          // Today in the company's time zone; the shell's branch, else the user's (part 2).
          invoice_date: me?.company ? lastDays(1, me.company.timezone).to : '',
          due_date: '',
          branch_id: proposedBranch(branches, shell.branchId ?? me?.user.branch_id ?? null),
          currency_id: base ? String(base.id) : '',
          exchange_rate: '',
          prices_include_tax: false,
          notes: '',
          items: [newLine()],
        },
  });
  const { isDirty, isSubmitting, errors } = form.formState;
  const brought = useBrought(form, currencies);

  // The last refusal, and the lines' errors as LinesEditor takes them (one object per answer).
  const [refusal, setRefusal] = useState<{ error: unknown; rest: string[] } | null>(arrival?.gone ? { error: null, rest: [t('invoices.form.gone')] } : null);
  const [lineErrors, setLineErrors] = useState<Record<string, string[]> | undefined>(undefined);
  // What was sent by a `POST` that got no answer: looked for on the server before another is sent.
  const [lost, setLost] = useState<InvoicePayload[]>(arrival?.lost ?? []);
  // The name of the values on the form, until they are saved.
  const [name, setName] = useState(() => arrival?.name ?? newName());
  const [approving, setApproving] = useState(Boolean(arrival?.approve));
  const [deleting, setDeleting] = useState(false);
  // A save asked while a customer's currency or a rate is still on its way: it runs when that is in.
  const [waiting, setWaiting] = useState(false);

  // A move this form makes (after a save, a delete, to S3-02) waits for a render with the guard off.
  const [going, setGoing] = useState<{ to: string; state?: Arrival; replace?: boolean } | null>(null);
  useEffect(() => {
    if (!going) return;
    void (async () => {
      // To S3-02: this place in the history holds what was typed too, so the back button brings it back.
      if (!going.replace) await navigate('.', { replace: true, state: going.state });
      await navigate(going.to, { state: going.state, replace: going.replace });
    })();
  }, [going, navigate]);

  // What the history brought is taken once: a reload neither asks again nor brings back older values.
  useEffect(() => {
    if (!arrival || going) return;
    void navigate('.', { replace: true, state: null });
    if (arrival.kept) {
      form.reset(arrival.kept, { keepDefaultValues: true });
      brought.recall(arrival.kept);
    }
    if (arrival.partner) {
      form.setValue('partner', arrival.partner);
      form.setValue('partner_id', arrival.partner.id, { shouldDirty: true });
      brought.customer(arrival.partner.id);
    }
    // Not again for a new `brought`, which every render gives.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [arrival, going, navigate, form]);

  useEffect(() => {
    if (arrival?.kept || arrival?.partner) return;
    const values = form.getValues();
    if (invoice) brought.recall(values);
    else if (values.partner_id !== null) brought.customer(values.partner_id, true);
    // Once, for the form as it opened.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  // Part 7: a new invoice starts on the customer, or on the first line when the customer is known.
  const isNew = !invoice;
  const settled = !arrival?.kept;
  useEffect(() => {
    // The lines are drawn anew from what the history kept: the focus waits until that is taken.
    if (!isNew || !settled) return;
    const known = form.getValues('partner_id') !== null;
    document.querySelector<HTMLElement>(known ? 'main [data-region="lines"] input' : 'main [data-field="partner_id"] input')?.focus();
  }, [isNew, settled, form]);

  // From the click: the resolver runs before the mutation is pending, and the form is never sent twice (part 4).
  const busy = waiting || isSubmitting || save.isPending || approve.isPending || remove.isPending || going !== null;
  const mayApprove = can('invoices.approve');

  const refuse = (error: unknown, note?: string) => {
    const errors = error instanceof ApiError ? error.errors : {};
    // The refusal's own words, which RefusalAlert says first.
    const said = error instanceof ApiError ? error.message : null;
    const rest = Object.entries(errors).flatMap(([key, messages]) => {
      if ((HEADER as readonly string[]).includes(key)) return [];
      const [, n, name] = ITEM.exec(key) ?? [];
      if (n === undefined) return messages;
      return SHOWN.includes(name!) ? [] : messages.map((message) => t('invoices.form.lineError', { n: Number(n) + 1, message }));
    });
    setRefusal({ error, rest: [...(note ? [note] : []), ...new Set(rest.filter((text) => text !== said))] });
    for (const name of HEADER) {
      const message = errors[name]?.[0];
      if (message) form.setError(name, { type: 'server', message });
    }
    setLineErrors(errors);
  };

  /** A refusal that may mean the invoice is no longer this form's draft; false when it is something else. */
  const changedElsewhere = async (error: unknown) => {
    if (!(error instanceof ApiError)) return false;
    if (error.status === 404) {
      // Deleted: what was typed goes on as a new invoice.
      setGoing({ to: '/sales-invoices/new', state: { kept: form.getValues(), name, gone: true }, replace: true });
      return true;
    }
    // Approved meanwhile, maybe by this form whose answer was lost: read again, the page opens S3-09.
    if (error.code !== 'document_not_draft') return false;
    const { data } = await reread();
    return data !== undefined && data.status !== 'draft';
  };

  /** Saves the form; the saved invoice, or null when refused (its errors are placed). */
  const persist = async (values: InvoiceForm) => {
    setRefusal(null);
    setLineErrors(undefined);
    const body = toPayload(values);
    let id = invoice?.id;
    let sent = false;
    try {
      if (id === undefined && lost.length > 0) id = (await findSaved(lost, me!.user.id)) ?? undefined;
      sent = true;
      const saved = await save.mutateAsync({ id, body });
      sessionStorage.setItem(SAVED, [...savedNames().slice(-50), name].join(' '));
      setName(newName());
      return saved;
    } catch (error) {
      if (await changedElsewhere(error)) return null;
      // A found draft may hold the content its own lost answer was for: that is looked for next time too.
      const unsure = !invoice && unanswered(error);
      if (unsure && sent) setLost((before) => [...before, body]);
      refuse(error, unsure ? t('invoices.form.lost') : undefined);
      return null;
    }
  };

  const saveDraft = form.handleSubmit(async (values) => {
    const saved = await persist(values);
    if (!saved) return;
    toast.show({ message: t('invoices.form.saved') });
    if (invoice) form.reset(toForm(saved));
    else setGoing({ to: `/sales-invoices/${saved.id}/edit`, replace: true });
  });

  const askApprove = form.handleSubmit(async (values) => {
    if (invoice && !isDirty) {
      // What is approved is what is on the screen: another user may have changed the draft since it was read.
      const { data, error } = await reread();
      if (error) return (await changedElsewhere(error)) ? undefined : refuse(error);
      if (!data || data.status !== 'draft') return;
      const same = samePayload(toPayload(toForm(data)), toPayload(values));
      setLineErrors(undefined);
      setRefusal(same ? null : { error: null, rest: [t('invoices.form.changedMeanwhile')] });
      if (same) return setApproving(true);
      form.reset(toForm(data));
      return brought.recall(toForm(data));
    }
    const saved = await persist(values);
    if (!saved) return;
    if (!invoice) return setGoing({ to: `/sales-invoices/${saved.id}/edit`, state: { approve: true }, replace: true });
    form.reset(toForm(saved));
    setApproving(true);
  });

  /** From the click: nothing is sent before the currency and the rate the last choice brings are in, or said to be missing. */
  const whenReady = async (send: () => Promise<void>) => {
    if (!brought.waiting()) return send();
    setWaiting(true);
    if (await brought.ready()) await send();
    setWaiting(false);
  };
  const onSave = () => void whenReady(saveDraft);
  const onApprove = () => void whenReady(askApprove);

  const confirmApprove = async () => {
    if (!invoice) return;
    setRefusal(null);
    setLineErrors(undefined);
    try {
      // The answer, or the reading after a lost one, is no draft: the page opens S3-09 and says its number.
      await approve.mutateAsync(invoice.id);
    } catch (error) {
      if (!(await changedElsewhere(error))) refuse(error, unanswered(error) ? t('invoices.form.approveLost') : undefined);
    }
  };

  const confirmDelete = async () => {
    if (!invoice) return;
    try {
      await remove.mutateAsync(invoice.id);
    } catch (error) {
      if (await changedElsewhere(error)) return;
      throw error;
    }
    toast.show({ message: t('invoices.list.deleted') });
    setGoing({ to: '/sales-invoices', replace: true });
  };

  const newCustomer = () => {
    // What S3-02 hands back: the values as they are now, whatever is half typed.
    const query = new URLSearchParams({ kind: 'customer', returnTo: pathname });
    setGoing({ to: `/partners/new?${query.toString()}`, state: { kept: form.getValues(), lost, name } });
  };

  const invalid = errors.items !== undefined || HEADER.some((name) => errors[name] && errors[name].type !== 'server');
  const message = invalid ? <FailureAlert error={null}>{t('invoices.form.summary')}</FailureAlert> : refusal ? <RefusalAlert {...refusal} /> : null;

  return (
    <FormProvider {...form}>
      <DocumentFormPage
        header={<PageHeader title={t(invoice ? 'invoices.form.title' : 'invoices.form.newTitle')} status={invoice && <StatusBadge kind='invoice' state='draft' />} autoFocus={Boolean(invoice)} />}
        unsaved={isDirty}
        leaveGuard={isDirty && going === null}
        busy={busy}
        main={
          mayApprove && (
            <Button.Root type='button' variant='primary' mode='filled' size='small' disabled={busy} aria-busy={approve.isPending || undefined} onClick={onApprove}>
              {approve.isPending ? t('invoices.form.approving') : t('invoices.form.approve')}
            </Button.Root>
          )
        }
        actions={
          <>
            <Button.Root type='submit' variant='neutral' mode='stroke' size='small' disabled={busy} aria-busy={save.isPending || undefined}>
              {save.isPending ? t('invoices.form.saving') : t('invoices.form.saveDraft')}
            </Button.Root>
            {invoice && <HeaderMenu menu={[{ label: t('invoices.form.deleteDraft'), icon: RiDeleteBinLine, tone: 'error', disabled: busy, onClick: () => setDeleting(true) }]} />}
          </>
        }
        message={message}
        onSubmit={(event) => {
          event.preventDefault();
          onSave();
        }}
        shortcuts={busy ? undefined : { save: onSave, post: mayApprove ? onApprove : undefined }}
        fields={
          <fieldset disabled={busy} className='contents'>
            <InvoiceHeader branches={branches} currencies={currencies} invoice={invoice} brought={brought} onNewCustomer={newCustomer} />
          </fieldset>
        }
        lines={
          <fieldset disabled={busy} className='contents'>
            <InvoiceLines currencies={currencies} own={invoice?.currency} errors={lineErrors} />
          </fieldset>
        }
        notes={
          <fieldset disabled={busy} className='contents'>
            <FormField name='notes' label={t('invoices.form.notes')} hint={t('invoices.form.notesHint')}>
              {(props) => <Textarea.Root simple {...props} {...form.register('notes')} rows={3} hasError={props['aria-invalid']} />}
            </FormField>
          </fieldset>
        }
      />
      {invoice && (
        <>
          <ApproveDialog open={approving} onOpenChange={setApproving} invoice={invoice} onConfirm={confirmApprove} />
          <ConfirmDialog
            open={deleting}
            onOpenChange={setDeleting}
            title={t('invoices.form.deleteDraft')}
            body={t('invoices.list.deleteBody', { customer: invoice.partner.name })}
            confirmLabel={t('invoices.form.deleteDraft')}
            tone='error'
            onConfirm={confirmDelete}
            error={refusalText(remove.error)}
          />
        </>
      )}
    </FormProvider>
  );
}
