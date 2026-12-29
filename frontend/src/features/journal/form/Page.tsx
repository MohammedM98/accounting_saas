import { zodResolver } from '@hookform/resolvers/zod';
import { RiDeleteBinLine } from '@remixicon/react';
import { useEffect, useState } from 'react';
import { FormProvider, useForm, useWatch } from 'react-hook-form';
import { useTranslation } from 'react-i18next';
import { Navigate, useLocation, useNavigate, useParams } from 'react-router';
import { useShellDefaults } from '@/app/layout/AppShell';
import { ErrorPage } from '@/app/errors/ErrorPage';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { DocumentFormPage } from '@/components/shared/layout/document-form-page';
import { HeaderMenu, PageHeader } from '@/components/shared/page-header';
import { StateBlock } from '@/components/shared/state-block';
import { StatusBadge } from '@/components/shared/status-badge';
import { toast } from '@/components/shared/toast';
import * as Button from '@/components/ui/button';
import { ApiError } from '@/lib/api';
import { lastDays } from '@/lib/date';
import { useCan, useMe } from '@/lib/permissions';
import { FailureAlert } from '@/features/auth/failure';
import { useActiveBranches, type Branch } from '@/features/branches/api';
import type { Currency } from '@/features/currencies/api';
import { useDeleteEntry, useEntryCurrencies, useJournalEntry, usePostEntry, useSaveEntry, type JournalEntry } from './api';
import { EntryHeader } from './Header';
import { EntryLines } from './Lines';
import { PostDialog } from './PostDialog';
import { emptyLine, entrySchema, NO_BRANCH, takesPartner, toForm, toPayload, toPreview, type EntryForm, type FormLine } from './schema';
import { EntryTotals } from './Totals';
import { usePreview } from './usePreview';

// S2-06 Journal entry form (docs/screens/S2.md, PK-05-P4-02 and P4-03) on DocumentFormPage: the header
// fields, the lines (`Lines.tsx`) with their base amounts and the totals (`Totals.tsx`) from the preview
// that runs 400 ms after a change (`usePreview.ts`), "حفظ كمسودة" (POST, then the edit route; PUT on a
// draft), "حذف المسودة" after a confirmation, and "ترحيل": a new or changed entry is saved first, a failed
// save stops there, then the confirmation of part 3 and the post, then S2-07. A refusal shows beside its
// field or line and in the message area; what has no place on the form is said there. A booked entry's
// edit route opens S2-07 (R-02). Ctrl+S saves and Ctrl+Enter posts (DocumentFormPage); the unsaved mark
// and the leave guard follow the form's changes (decision 93). Nothing is calculated here.

const HEADER = ['entry_date', 'branch_id', 'reference', 'description'] as const;
// The line fields the form shows (the partner only on a control account's line); a refusal of any other is said in the message area.
const SHOWN = /^lines\.(\d+)\.(account_id|partner_id|cost_center_id|description|currency_id|exchange_rate|debit|credit)$/;

// `post`: the posting asked on the new entry, opened once on its edit route.
type Arrival = { post?: boolean } | null;

export function JournalFormPage() {
  const { t } = useTranslation();
  const { id } = useParams();
  const arrival = useLocation().state as Arrival;
  const entry = useJournalEntry(id);
  const currencies = useEntryCurrencies();
  const branches = useActiveBranches();
  const me = useMe();
  const failed = entry.error ?? currencies.error ?? branches.error;
  // An edit waits for a fresh read, even after its own save: a cached copy is never saved back.
  const ready = currencies.data && branches.data && me.data && (id === undefined || (entry.data && entry.isFetchedAfterMount));

  if (entry.data && entry.data.status !== 'draft') return <Navigate replace to={`/journal-entries/${entry.data.id}`} />;
  if (failed && !ready) {
    return (
      <ErrorPage
        error={failed}
        onRetry={() => void Promise.all([currencies.refetch(), branches.refetch(), id === undefined ? null : entry.refetch()])}
        retrying={currencies.isFetching || branches.isFetching || entry.isFetching}
      />
    );
  }
  if (!ready) {
    return (
      <div className='flex flex-col gap-4'>
        <PageHeader title={t(id === undefined ? 'journal.form.newTitle' : 'journal.form.title')} />
        <StateBlock state='loading' shape='document' />
      </div>
    );
  }
  return <EntryFormBody key={id ?? 'new'} entry={id === undefined ? undefined : entry.data} currencies={currencies.data} branches={branches.data} arrival={arrival} />;
}

function EntryFormBody({ entry, currencies, branches, arrival }: { entry: JournalEntry | undefined; currencies: Currency[]; branches: Branch[]; arrival: Arrival }) {
  const { t } = useTranslation();
  const navigate = useNavigate();
  const can = useCan();
  const me = useMe().data;
  const shell = useShellDefaults();
  const base = currencies.find((currency) => currency.is_base);
  const save = useSaveEntry(entry?.id);
  const post = usePostEntry();
  const remove = useDeleteEntry();

  const form = useForm<EntryForm>({
    resolver: zodResolver(entrySchema(t)),
    defaultValues: entry
      ? toForm(entry)
      : {
          // Today in the company's time zone; the shell's branch, else the user's (part 2).
          entry_date: me?.company ? lastDays(1, me.company.timezone).to : '',
          branch_id: proposedBranch(branches, shell.branchId ?? me?.user.branch_id ?? null),
          reference: '',
          description: '',
          lines: [emptyLine(base), emptyLine(base)],
        },
  });

  // The last refusal, and the lines' errors as LinesEditor takes them (one object per answer).
  const [refusal, setRefusal] = useState<{ error: unknown; rest: string[] } | null>(null);
  const [lineErrors, setLineErrors] = useState<Record<string, string[]> | undefined>(undefined);
  const [posting, setPosting] = useState(Boolean(arrival?.post));
  const [deleting, setDeleting] = useState(false);
  // A move this form makes (after a save, a post, a delete) waits for a render with the guard off.
  const [going, setGoing] = useState<{ to: string; state?: Arrival; replace?: boolean } | null>(null);
  useEffect(() => {
    if (going) void navigate(going.to, { state: going.state, replace: going.replace });
  }, [going, navigate]);

  // The posting asked from the new entry opens here, once: a reload does not ask again.
  useEffect(() => {
    if (arrival?.post) void navigate('.', { replace: true, state: null });
  }, [arrival, navigate]);

  // A new entry starts on the date (part 7).
  useEffect(() => {
    if (!entry) form.setFocus('entry_date');
  }, [entry, form]);

  // From the click: the resolver runs before the mutation is pending, and the form is never sent twice (part 4).
  const busy = form.formState.isSubmitting || save.isPending || post.isPending || remove.isPending || going !== null;
  const mayPost = can('journal.post');
  const [entryDate, lines] = useWatch({ control: form.control, name: ['entry_date', 'lines'] });
  const preview = usePreview(toPreview(entryDate, lines, currencies));

  const refuse = (error: unknown) => {
    setRefusal({ error, rest: unplaced(error, form.getValues('lines')) });
    if (!(error instanceof ApiError)) return;
    for (const name of HEADER) {
      const message = error.errors[name]?.[0];
      if (message) form.setError(name, { type: 'server', message });
    }
    setLineErrors(error.errors);
  };

  /** Saves the form; the saved entry, or null when refused (its errors are placed). */
  const persist = async (values: EntryForm) => {
    setRefusal(null);
    try {
      const saved = await save.mutateAsync(toPayload(values, currencies));
      setLineErrors(undefined);
      return saved;
    } catch (error) {
      // Someone posted it meanwhile: the view opens (part 3).
      if (error instanceof ApiError && error.code === 'entry_not_draft' && entry) setGoing({ to: `/journal-entries/${entry.id}`, replace: true });
      else refuse(error);
      return null;
    }
  };

  const saveDraft = form.handleSubmit(async (values) => {
    const saved = await persist(values);
    if (!saved) return;
    toast.show({ message: t('journal.form.saved') });
    if (entry) form.reset(toForm(saved));
    else setGoing({ to: `/journal-entries/${saved.id}/edit`, replace: true });
  });

  const askPost = form.handleSubmit(async (values) => {
    if (entry && !form.formState.isDirty) return setPosting(true);
    const saved = await persist(values);
    if (!saved) return;
    if (!entry) return setGoing({ to: `/journal-entries/${saved.id}/edit`, state: { post: true }, replace: true });
    form.reset(toForm(saved));
    setPosting(true);
  });

  const confirmPost = async () => {
    if (!entry) return;
    setRefusal(null);
    try {
      const booked = await post.mutateAsync(entry.id);
      toast.show({ message: t('journal.form.posted', { number: booked.number }) });
      setGoing({ to: `/journal-entries/${entry.id}`, replace: true });
    } catch (error) {
      // The dialog closes; the refusal is said on the form, beside its lines where it has a place.
      if (error instanceof ApiError && error.code === 'entry_not_draft') setGoing({ to: `/journal-entries/${entry.id}`, replace: true });
      else refuse(error);
    }
  };

  const confirmDelete = async () => {
    if (!entry) return;
    try {
      await remove.mutateAsync(entry.id);
    } catch (error) {
      if (!(error instanceof ApiError && error.code === 'entry_not_draft')) throw error;
      return setGoing({ to: `/journal-entries/${entry.id}`, replace: true });
    }
    toast.show({ message: t('journal.list.deleted') });
    setGoing({ to: '/journal-entries', replace: true });
  };

  const invalid = HEADER.some((name) => form.formState.errors[name]?.type !== 'server' && form.formState.errors[name]);
  const message = invalid ? <FailureAlert error={null}>{t('journal.form.summary')}</FailureAlert> : refusal ? <Refusal {...refusal} /> : null;

  const saveLabel = save.isPending ? t('journal.form.saving') : t('journal.form.saveDraft');
  return (
    <FormProvider {...form}>
      <DocumentFormPage
        header={<PageHeader title={t(entry ? 'journal.form.title' : 'journal.form.newTitle')} status={entry && <StatusBadge kind='entry' state='draft' />} autoFocus={Boolean(entry)} />}
        unsaved={form.formState.isDirty}
        leaveGuard={form.formState.isDirty && going === null}
        main={
          mayPost && (
            <Button.Root type='button' variant='primary' mode='filled' size='small' disabled={busy} aria-busy={post.isPending || undefined} onClick={() => void askPost()}>
              {post.isPending ? t('journal.form.posting') : t('journal.form.post')}
            </Button.Root>
          )
        }
        actions={
          <>
            <Button.Root type='submit' variant='neutral' mode='stroke' size='small' disabled={busy} aria-busy={save.isPending || undefined}>
              {saveLabel}
            </Button.Root>
            {entry && <HeaderMenu menu={[{ label: t('journal.form.deleteDraft'), icon: RiDeleteBinLine, tone: 'error', disabled: busy, onClick: () => setDeleting(true) }]} />}
          </>
        }
        message={message}
        onSubmit={(event) => void saveDraft(event)}
        shortcuts={busy ? undefined : { save: () => void saveDraft(), post: mayPost ? () => void askPost() : undefined }}
        fields={
          <fieldset disabled={busy} className='contents'>
            <EntryHeader branches={branches} own={entry?.branch ?? null} />
          </fieldset>
        }
        lines={
          <fieldset disabled={busy} className='contents'>
            <EntryLines currencies={currencies} preview={preview.data} current={preview.current} errors={lineErrors} />
          </fieldset>
        }
        totals={base && <EntryTotals preview={preview.data} base={base} />}
      />
      {entry && (
        <>
          <PostDialog open={posting} onOpenChange={setPosting} body={toPayload(form.getValues(), currencies)} places={base?.decimal_places ?? 2} onConfirm={confirmPost} />
          <ConfirmDialog
            open={deleting}
            onOpenChange={setDeleting}
            title={t('journal.form.deleteDraft')}
            body={t('journal.list.deleteBody', { description: entry.description })}
            confirmLabel={t('journal.form.deleteDraft')}
            tone='error'
            onConfirm={confirmDelete}
            error={remove.error instanceof ApiError ? remove.error.message : undefined}
          />
        </>
      )}
    </FormProvider>
  );
}

/** The proposed branch, when it is an active one; otherwise none, so the select never hides what is sent. */
function proposedBranch(branches: Branch[], id: number | null) {
  return id !== null && branches.some((branch) => branch.id === id) ? String(id) : NO_BRANCH;
}

/** What a refusal says of a field the form has no place for (`lines`, the partner of a line that shows none), read when it comes: the lines may change after. */
function unplaced(error: unknown, lines: FormLine[]): string[] {
  if (!(error instanceof ApiError)) return [];
  const placed = (key: string) => {
    if ((HEADER as readonly string[]).includes(key)) return true;
    const [, n, field] = SHOWN.exec(key) ?? [];
    return field !== undefined && (field !== 'partner_id' || takesPartner(lines[Number(n)]));
  };
  return [...new Set(Object.entries(error.errors).flatMap(([key, messages]) => (placed(key) ? [] : messages)))].filter((text) => text !== error.message);
}

/** A refusal: its message, then what `unplaced` found. */
function Refusal({ error, rest }: { error: unknown; rest: string[] }) {
  if (!(error instanceof ApiError)) return <FailureAlert error={error} />;
  return (
    <FailureAlert error={error}>
      {rest.length > 0 ? (
        <span className='flex flex-col gap-1'>
          <span>{error.message}</span>
          {rest.map((text) => (
            <span key={text}>{text}</span>
          ))}
        </span>
      ) : undefined}
    </FailureAlert>
  );
}
