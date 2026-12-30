import { useEffect, useId, useRef, useSyncExternalStore, type FormEvent, type KeyboardEvent, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { useBlocker } from 'react-router';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { bottomBar } from '@/lib/bottom-bar';
import { cn } from '@/utils/cn';
import { pageColumn } from './list-page';

// The simple-form foundation (ui-prompts 1.3, S1-09 part 1): the page header with the main action,
// the message area, the sections in one column of a comfortable reading width. On a phone the
// actions leave the header for a bar fixed at the bottom of the screen. The whole page is one
// `<form>`, so the main action is a plain submit button wherever it sits.
//
// The phone helpers below are shared by the document form and the settings page.

const PHONE = '(max-width: 767.98px)';

function subscribe(onChange: () => void) {
  if (typeof window.matchMedia !== 'function') return () => {};
  const query = window.matchMedia(PHONE);
  query.addEventListener('change', onChange);
  return () => query.removeEventListener('change', onChange);
}

/** Below md (768 px), where the forms move their actions to the bottom bar. No media queries: a wide screen. */
export function usePhone() {
  return useSyncExternalStore(
    subscribe,
    () => typeof window.matchMedia === 'function' && window.matchMedia(PHONE).matches,
    () => false,
  );
}

/** The actions in order, the main one last, at the end of the header on a wide screen. */
export function HeaderActions({ main, actions }: { main?: ReactNode; actions?: ReactNode }) {
  if (!main && !actions) return null;
  return (
    <div data-region='actions' className='flex flex-wrap items-center gap-2 print:hidden'>
      {actions}
      {main && (
        <div data-main-action className='contents'>
          {main}
        </div>
      )}
    </div>
  );
}

/**
 * The phone's bar at the foot of the page, with whatever must stay in sight above it (the totals of
 * a document form). It sticks to the bottom of the screen while the page scrolls and rests at the
 * panel's foot at the end, so it never covers the last field. The main action comes first, at the
 * start side, and takes the room left.
 */
export function BottomDock({ main, actions, above }: { main?: ReactNode; actions?: ReactNode; above?: ReactNode }) {
  if (!main && !actions && !above) return null;
  return (
    // The panel's content has px-4 (sm: px-5) and py-5; the dock runs out to the panel's edges.
    <div ref={bottomBar} className='sticky bottom-0 z-20 -mx-4 -mb-5 mt-auto sm:-mx-5 flex flex-col rounded-b-2xl border-t border-stroke-soft-200 bg-bg-white-0 shadow-regular-md print:hidden'>
      {above && (
        <div data-region='totals' className='border-b border-stroke-soft-200 px-4 py-3 sm:px-5'>
          {above}
        </div>
      )}
      {(main || actions) && (
        <div data-region='bottom-bar' className='flex items-center gap-2 px-4 pt-3 sm:px-5 pb-[max(env(safe-area-inset-bottom),0.75rem)]'>
          {main && (
            <div data-main-action className='flex flex-1 *:w-full'>
              {main}
            </div>
          )}
          {actions}
        </div>
      )}
    </div>
  );
}

/** The title row: the screen's `PageHeader` at the start, the actions at the end on a wide screen. */
export function HeaderRow({ header, mark, main, actions, phone }: { header: ReactNode; mark?: ReactNode; main?: ReactNode; actions?: ReactNode; phone: boolean }) {
  return (
    <div data-region='header' className='flex flex-wrap items-center justify-between gap-3'>
      <div className='flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1'>
        {header}
        {mark}
      </div>
      {!phone && <HeaderActions main={main} actions={actions} />}
    </div>
  );
}

export type FormPageProps = {
  /** `PageHeader` (PK-00-P4-13): the title, "مستخدم جديد" or the user's name. */
  header: ReactNode;
  /** The one main action, a submit button ("حفظ"). Left out when the form is read-only. */
  main?: ReactNode;
  /** The other actions, before the main one: "إلغاء". */
  actions?: ReactNode;
  /** A `409` or `423`, and the summary of a `422`, at the top of the form. */
  message?: ReactNode;
  onSubmit: (event: FormEvent<HTMLFormElement>) => void;
  onKeyDown?: (event: KeyboardEvent<HTMLFormElement>) => void;
  /**
   * Leaving would lose what was typed (decision 93): a field changed and the form is not saving. Every move
   * inside the app asks first, and closing the tab asks the browser's question. Pass `isDirty && !saving`:
   * the move a save makes runs while the guard is off.
   */
  leaveGuard?: boolean;
  /** The `FormSection`s, one under the other. */
  children: ReactNode;
};

/** A named group of fields: the title, an optional line, the fields one under the other. */
export function FormSection({ title, line, children }: { title: string; line?: ReactNode; children: ReactNode }) {
  const titleId = useId();
  return (
    <section role='group' aria-labelledby={titleId} className='flex flex-col gap-4 border-t border-stroke-soft-200 pt-5 first:border-t-0 first:pt-0'>
      <div className='flex flex-col gap-1'>
        <h2 id={titleId} className='text-label-md text-text-strong-950'>
          {title}
        </h2>
        {line && <p className='text-paragraph-sm text-text-sub-600'>{line}</p>}
      </div>
      {children}
    </section>
  );
}

/** One read-only line of a form: its label, and its value with any button beside it. */
export type FormFact = {
  label: string;
  value: ReactNode;
  /** A moment, number or code: left to right, with tabular figures. */
  ltr?: boolean;
};

/**
 * The read-only lines of a form section ("الأمان والحالة" of S1-09): each label at the start, then its
 * value and its buttons, divided by hairlines; on a narrow screen the value wraps under its label.
 */
export function FormFacts({ facts }: { facts: FormFact[] }) {
  return (
    <dl className='flex flex-col divide-y divide-stroke-soft-200'>
      {facts.map((fact) => (
        <div key={fact.label} className='flex flex-wrap items-center gap-x-6 gap-y-2 py-3 first:pt-0 last:pb-0'>
          {/* A fixed label width keeps every value, and its badge, starting on one line. */}
          <dt className='w-32 shrink-0 text-paragraph-sm text-text-sub-600'>{fact.label}</dt>
          <dd dir={fact.ltr ? 'ltr' : undefined} className={cn('flex items-center gap-3 text-paragraph-sm text-text-strong-950', fact.ltr && 'num')}>
            {fact.value}
          </dd>
        </div>
      ))}
    </dl>
  );
}

/**
 * The unsaved-changes guard (decision 93), mounted only while there is something to lose: a move inside
 * the app (a link, the back button, the form's own "إلغاء") waits on a `ConfirmDialog`, and closing or
 * reloading the tab gets the browser's own question, whose words no page may set. A document form
 * gives its screen file's title (S2-06: «لديك تغييرات غير محفوظة»).
 */
export function LeaveGuard({ title }: { title?: string }) {
  const { t } = useTranslation();
  const blocker = useBlocker(true);
  // The dialog also reports itself closed after "ترك التغييرات": only "إلغاء", Escape and the close button stay.
  const leaving = useRef(false);
  // A move let through may keep the form on screen (a new address of the same page): the next one asks afresh.
  useEffect(() => {
    if (blocker.state === 'blocked') leaving.current = false;
  }, [blocker.state]);
  useEffect(() => {
    // preventDefault asks in current browsers; returnValue in the older ones still in use.
    const ask = (event: BeforeUnloadEvent) => {
      event.preventDefault();
      event.returnValue = '';
    };
    window.addEventListener('beforeunload', ask);
    return () => window.removeEventListener('beforeunload', ask);
  }, []);
  return (
    <ConfirmDialog
      open={blocker.state === 'blocked'}
      onOpenChange={(open) => !open && !leaving.current && blocker.reset?.()}
      title={title ?? t('leaveGuard.title')}
      body={t('leaveGuard.body')}
      confirmLabel={t('leaveGuard.leave')}
      tone='error'
      onConfirm={() => {
        leaving.current = true;
        blocker.proceed?.();
      }}
    />
  );
}

export function FormPage({ header, main, actions, message, onSubmit, onKeyDown, leaveGuard = false, children }: FormPageProps) {
  const phone = usePhone();
  return (
    // On a phone a focused field scrolls clear of the bottom bar (WCAG 2.4.11).
    <form noValidate onSubmit={onSubmit} onKeyDown={onKeyDown} className={cn(pageColumn, 'max-md:**:scroll-mb-24')}>
      <HeaderRow header={header} main={main} actions={actions} phone={phone} />
      {message && <div data-region='message'>{message}</div>}
      {/* One column, at most a comfortable reading width (S1-09 part 1). */}
      <div data-region='sections' className='flex w-full max-w-2xl flex-col gap-6'>
        {children}
      </div>
      {phone && <BottomDock main={main} actions={actions} />}
      {leaveGuard && <LeaveGuard />}
    </form>
  );
}
