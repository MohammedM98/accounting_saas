import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { bottomBar } from '@/lib/bottom-bar';

// The public-page foundation (ui-prompts 1.3, S1-01 to S1-05 part 1): the plain page ground with one
// centred card: the product name, the heading, the message area, the form, and the links under it.
// On a phone the card takes the full width with the standard side margins. A form of several sections
// (S1-02) asks for the wider card, and its main button in `AuthPageAction` stays fixed at the bottom of
// a phone's screen.

export type AuthPageProps = {
  /** "تسجيل الدخول", "إنشاء شركة جديدة". */
  title: string;
  /** A line under the heading, such as where the reset link was sent. */
  line?: ReactNode;
  /** A `409`, `423` or `429`, and the notices that bring the user here. */
  message?: ReactNode;
  /** The form, its main button across the card's width. */
  children: ReactNode;
  /** The links under the form: "نسيت كلمة المرور؟", "إنشاء شركة جديدة". */
  footer?: ReactNode;
  /** The wider card, for a form in sections (S1-02). */
  wide?: boolean;
};

export function AuthPage({ title, line, message, children, footer, wide }: AuthPageProps) {
  const { t } = useTranslation();
  return (
    <main className='flex min-h-dvh flex-col items-center justify-center bg-bg-weak-50 px-4 py-10'>
      <div className={`flex w-full flex-col gap-6 ${wide ? 'max-w-2xl' : 'max-w-md'}`}>
        {/* Wide: below md a focused field scrolls clear of the fixed button bar (WCAG 2.4.11). */}
        <div className={`flex flex-col gap-6 rounded-2xl bg-bg-white-0 p-6 shadow-regular-sm ring-1 ring-stroke-soft-200 ring-inset sm:p-8 ${wide ? 'max-md:**:scroll-mb-20' : ''}`}>
          <div className='flex flex-col gap-1.5'>
            {/* The product's name at the top of the card, one configuration value (plan A9). */}
            <p className='mb-4 text-label-md text-text-sub-600'>{t('app.name')}</p>
            <h1 className='text-title-h5 text-text-strong-950'>{title}</h1>
            {line && <p className='text-paragraph-sm text-text-sub-600'>{line}</p>}
          </div>
          {message && <div data-region='message'>{message}</div>}
          {children}
        </div>
        {footer && <div className='flex flex-wrap items-center justify-center gap-x-6 gap-y-2 text-paragraph-sm'>{footer}</div>}
      </div>
    </main>
  );
}

/**
 * The form's main button. Below md (768 px) it sticks to the bottom of the screen while the form
 * scrolls, running out to the card's edges, and rests at the card's foot at the end; from md up it
 * sits in its place under the fields.
 */
export function AuthPageAction({ children }: { children: ReactNode }) {
  return (
    <div
      ref={bottomBar}
      data-main-action
      className='sticky bottom-0 z-10 -mx-6 -mb-6 rounded-b-2xl border-t border-stroke-soft-200 bg-bg-white-0 px-6 pt-3 pb-[max(env(safe-area-inset-bottom),0.75rem)] sm:-mx-8 sm:-mb-8 sm:px-8 md:static md:m-0 md:rounded-none md:border-0 md:bg-transparent md:p-0 *:w-full'
    >
      {children}
    </div>
  );
}
