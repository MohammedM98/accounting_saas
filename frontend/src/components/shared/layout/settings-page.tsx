import { useEffect, useRef, type FormEvent, type ReactNode } from 'react';
import * as TabMenu from '@/components/ui/tab-menu-horizontal';
import { cn } from '@/utils/cn';
import { BottomDock, usePhone } from './form-page';
import { pageColumn } from './list-page';

// The settings foundation (ui-prompts 1.3, S1-12 part 1): the page header, the message area, the
// tabs, the tab's sections and "حفظ" at the end of the tab. Each tab is its own route: the screen
// holds the current tab from its address and the foundation only reports a choice. The tabs follow
// the page's direction, so Left moves to the next tab in Arabic; on a phone they scroll sideways and
// "حفظ" moves to the bottom bar. With `saveShortcut`, Ctrl+S saves the open tab as its "حفظ" would
// (S1-12 part 7).

export type SettingsTab = { key: string; label: string };

export type SettingsPageProps = {
  /** `PageHeader` (PK-00-P4-13): "إعدادات الشركة". */
  header: ReactNode;
  message?: ReactNode;
  /** The tab list's name for a screen reader. */
  label: string;
  tabs: SettingsTab[];
  tab: string;
  onTabChange: (tab: string) => void;
  /** "حفظ" of the tab, a submit button; left out on a tab that only shows (the numbering) or read-only. */
  save?: ReactNode;
  onSubmit?: (event: FormEvent<HTMLFormElement>) => void;
  /** The current tab's sections (`FormSection`). */
  children: ReactNode;
  /** The link to the next step of a flow (F2). */
  footer?: ReactNode;
  /** Ctrl+S presses the tab's "حفظ" (S1-12; S1-07 has no shortcut). */
  saveShortcut?: boolean;
  /**
   * The page was drawn again for a tab just chosen: its tab takes the focus, so the next arrow key
   * still moves between the tabs (a screen whose tabs are different components remounts the page).
   */
  focusTab?: boolean;
};

export function SettingsPage({ header, message, label, tabs, tab, onTabChange, save, onSubmit, children, footer, saveShortcut = false, focusTab = false }: SettingsPageProps) {
  const phone = usePhone();
  const list = useRef<HTMLDivElement>(null);
  useEffect(() => {
    if (focusTab) list.current?.querySelector<HTMLElement>('[role=tab][data-state=active]')?.focus();
  }, [focusTab, tab]);
  return (
    <form
      noValidate
      onSubmit={onSubmit}
      onKeyDown={(event) => {
        // By the key's place, so an Arabic layout (where it types "س") saves too.
        if (!saveShortcut || !(event.ctrlKey || event.metaKey) || (event.code !== 'KeyS' && event.key.toLowerCase() !== 's')) return;
        // A dialog or a select's list sits outside the form in the page: its keys stay its own.
        if (!event.currentTarget.contains(event.target as Node)) return;
        event.preventDefault();
        if (event.repeat) return;
        // Only a "حفظ" that can be pressed: none on a read-only tab, a disabled one while saving.
        const button = event.currentTarget.querySelector<HTMLButtonElement>('button[type=submit]:not(:disabled)');
        if (button) event.currentTarget.requestSubmit(button);
      }}
      // On a phone a focused field scrolls clear of the bottom bar (WCAG 2.4.11), as in FormPage.
      className={cn(pageColumn, 'max-md:**:scroll-mb-24')}
    >
      <div data-region='header'>{header}</div>
      {message && <div data-region='message'>{message}</div>}
      <TabMenu.Root value={tab} onValueChange={onTabChange} className='flex flex-col gap-6'>
        <div data-region='tabs' ref={list}>
          <TabMenu.List aria-label={label}>
            {tabs.map((item) => (
              <TabMenu.Trigger key={item.key} value={item.key}>
                {item.label}
              </TabMenu.Trigger>
            ))}
          </TabMenu.List>
        </div>
        {/* Only the current tab is drawn: the others are other routes. */}
        <TabMenu.Content value={tab} data-region='tab' className='rounded-lg focus-visible:focus-ring'>
          <div className='flex w-full max-w-2xl flex-col gap-6'>
            {children}
            {save && !phone && (
              <div data-main-action className='flex border-t border-stroke-soft-200 pt-5'>
                {save}
              </div>
            )}
          </div>
        </TabMenu.Content>
      </TabMenu.Root>
      {footer && (
        <div data-region='footer' className='mt-auto flex justify-end border-t border-stroke-soft-200 pt-4'>
          {footer}
        </div>
      )}
      {phone && <BottomDock main={save} />}
    </form>
  );
}
