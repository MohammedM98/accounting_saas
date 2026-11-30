import type { FormEvent, ReactNode } from 'react';
import * as TabMenu from '@/components/ui/tab-menu-horizontal';
import { BottomDock, usePhone } from './form-page';
import { pageColumn } from './list-page';

// The settings foundation (ui-prompts 1.3, S1-12 part 1): the page header, the message area, the
// tabs, the tab's sections and "حفظ" at the end of the tab. Each tab is its own route: the screen
// holds the current tab from its address and the foundation only reports a choice. The tabs follow
// the page's direction, so Left moves to the next tab in Arabic; on a phone they scroll sideways and
// "حفظ" moves to the bottom bar.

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
};

export function SettingsPage({ header, message, label, tabs, tab, onTabChange, save, onSubmit, children, footer }: SettingsPageProps) {
  const phone = usePhone();
  return (
    <form noValidate onSubmit={onSubmit} className={pageColumn}>
      <div data-region='header'>{header}</div>
      {message && <div data-region='message'>{message}</div>}
      <TabMenu.Root value={tab} onValueChange={onTabChange} className='flex flex-col gap-6'>
        <div data-region='tabs'>
          <TabMenu.List aria-label={label}>
            {tabs.map((item) => (
              <TabMenu.Trigger key={item.key} value={item.key}>
                {item.label}
              </TabMenu.Trigger>
            ))}
          </TabMenu.List>
        </div>
        {/* Only the current tab is drawn: the others are other routes. */}
        <TabMenu.Content value={tab} data-region='tab' className='outline-none'>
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
