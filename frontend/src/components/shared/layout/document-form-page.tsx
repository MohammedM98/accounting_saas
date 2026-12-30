import { useLayoutEffect, useRef, type FormEvent, type KeyboardEvent, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { cn } from '@/utils/cn';
import { BottomDock, HeaderRow, LeaveGuard, usePhone } from './form-page';
import { pageColumn } from './list-page';

// The document-form foundation (ui-prompts 1.3, S2-06 part 1, the pattern every document form
// copies): the page header with the state and the unsaved mark, the message area, the header fields
// in a grid, the lines area in the table style, the totals at the end side under the lines, the notes and
// the attachments. On a phone the actions move to a bar fixed at the bottom with the totals fixed above it.
//
// Keyboard first (ui-prompts 1.5): Ctrl+S saves the draft and Ctrl+Enter opens the posting, from any
// field of the form. The page is one `<form>`; what each action does is the screen's.

/** The controls a refusal marked, in the page's order. */
export const REFUSED = '[aria-invalid="true"]';

export type DocumentFormPageProps = {
  /** `PageHeader` (PK-00-P4-13): the title, and the `StatusBadge` once the document is a draft. */
  header: ReactNode;
  /** Something changed since the last save or load: "تغييرات غير محفوظة" beside the title. */
  unsaved?: boolean;
  /** The one main action, "ترحيل" or "اعتماد", shown only for its ability. */
  main?: ReactNode;
  /** The other actions, before the main one: "حفظ كمسودة", the menu. */
  actions?: ReactNode;
  /** A `409` or `423`, and the summary of a `422`. */
  message?: ReactNode;
  /** The header fields; one that runs across the grid takes `col-span-full`. */
  fields: ReactNode;
  /** `LinesEditor` (PK-00-P4-1x), with "إضافة سطر" under it. */
  lines: ReactNode;
  /** `TotalsPanel`, from the server's preview only. */
  totals?: ReactNode;
  /** The notes, across the width under the totals. */
  notes?: ReactNode;
  /** The attachments panel (PK-07). */
  attachments?: ReactNode;
  onSubmit: (event: FormEvent<HTMLFormElement>) => void;
  /** Left out while saving or read-only, as the buttons are. */
  shortcuts?: { save?: () => void; post?: () => void };
  /** Leaving would lose what was typed (decision 93): pass `isDirty && !saving`, as `FormPage` takes it. */
  leaveGuard?: boolean;
  /**
   * The form is sending, its fields and buttons switched off: the browser takes the focus from a switched-off
   * box, so once this ends the focus goes to the first refused field, else back to where it was.
   */
  busy?: boolean;
};

export function DocumentFormPage({ header, unsaved = false, main, actions, message, fields, lines, totals, notes, attachments, onSubmit, shortcuts, leaveGuard = false, busy = false }: DocumentFormPageProps) {
  const { t } = useTranslation();
  const phone = usePhone();
  const form = useRef<HTMLFormElement>(null);
  const held = useRef<{ box: HTMLElement; label: string | null } | null>(null);
  useLayoutEffect(() => {
    if (busy) {
      const focused = document.activeElement;
      held.current = focused instanceof HTMLElement && form.current?.contains(focused) ? { box: focused, label: focused.getAttribute('aria-label') } : null;
      return;
    }
    if (!held.current) return;
    const { box, label } = held.current;
    // The lines are drawn anew from a saved answer: the cell of the same name takes the place of the one that went.
    const back = box.isConnected || !label ? box : form.current?.querySelector<HTMLElement>(`[aria-label="${CSS.escape(label)}"]`);
    (form.current?.querySelector<HTMLElement>(REFUSED) ?? back)?.focus();
    held.current = null;
  }, [busy]);

  const onKeyDown = (event: KeyboardEvent<HTMLFormElement>) => {
    // A dialog of the page (the leave guard, a menu) sits in a portal: its keys reach the form through React, never its shortcuts.
    if (!(event.ctrlKey || event.metaKey) || !event.currentTarget.contains(event.target as Node)) return;
    const key = event.key.toLowerCase() === 's' ? 'save' : event.key === 'Enter' ? 'post' : null;
    if (!key) return;
    // Neither the browser's "save page" nor the form's implicit submit; a held key runs it once.
    event.preventDefault();
    if (!event.repeat) shortcuts?.[key]?.();
  };

  const mark = unsaved && (
    <span role='status' className='flex items-center gap-1.5 text-paragraph-sm text-text-sub-600'>
      <span aria-hidden className='size-1.5 rounded-full bg-warning-base' />
      {t('foundations.form.unsaved')}
    </span>
  );

  // On a phone every control scrolls clear of the bar at the bottom, as in FormPage, and of a toast above it: a save
  // refused soon after another would take the focus to a line under "تم حفظ المسودة".
  return (
    <form ref={form} noValidate onSubmit={onSubmit} onKeyDown={onKeyDown} className={cn(pageColumn, 'max-md:**:scroll-mb-48')}>
      <HeaderRow header={header} mark={mark} main={main} actions={actions} phone={phone} />
      {message && <div data-region='message'>{message}</div>}
      <div data-region='fields' className='grid gap-4 sm:grid-cols-2 lg:grid-cols-3'>
        {fields}
      </div>
      {/* The lines scroll sideways inside their region; the page never does. */}
      <div data-region='lines' className='min-w-0'>
        {lines}
      </div>
      {totals && !phone && (
        <div data-region='totals' className='flex justify-end'>
          <div className='w-full max-w-sm'>{totals}</div>
        </div>
      )}
      {notes && <div data-region='notes'>{notes}</div>}
      {attachments && <div data-region='attachments'>{attachments}</div>}
      {phone && <BottomDock main={main} actions={actions} above={totals} />}
      {leaveGuard && <LeaveGuard title={t('foundations.form.leaveTitle')} />}
    </form>
  );
}
