import { RiErrorWarningLine } from '@remixicon/react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import * as Alert from '@/components/ui/alert';
import { api, navigation as fullPage } from '@/lib/api';
import { cn } from '@/utils/cn';

// The frame every signed-in page sits in, drawn once (ui-prompts UI-3): the page ground with the skip
// link, and the raised white panel. The shell (S1-06) and the plain page of S1-14 both use it.

export function Ground({ children }: { children: ReactNode }) {
  const { t } = useTranslation();
  return (
    <div className='flex min-h-dvh bg-bg-weak-50'>
      <a
        href='#content'
        className='sr-only rounded-lg bg-bg-white-0 px-4 py-2 text-label-sm text-text-strong-950 shadow-regular-md focus:not-sr-only focus:fixed focus:start-4 focus:top-4 focus:z-50'
      >
        {t('shell.skipLink')}
      </a>
      {children}
    </div>
  );
}

/** `alone` on a page without the sidebar: the panel keeps its margin on every side. */
export function Panel({ alone = false, children }: { alone?: boolean; children: ReactNode }) {
  return (
    <div className={cn('flex min-w-0 flex-1 flex-col p-2', !alone && 'lg:ps-0')}>
      <div className='flex min-h-[calc(100dvh-1rem)] min-w-0 flex-col rounded-2xl bg-bg-white-0 shadow-regular-sm ring-1 ring-stroke-soft-200 ring-inset'>
        {children}
      </div>
    </div>
  );
}

/**
 * The page inside the panel; `#content` is the skip link's target. A column, so a page foundation
 * can grow to the panel's foot and put its pager there.
 */
export function Content({ children }: { children: ReactNode }) {
  return (
    <main id='content' tabIndex={-1} className='flex flex-1 flex-col px-4 py-5 outline-none sm:px-5'>
      {children}
    </main>
  );
}

/** A page without the sidebar: when the shell itself could not load (S1-14). */
export function PlainPage({ children }: { children: ReactNode }) {
  return (
    <Ground>
      <Panel alone>
        <Content>{children}</Content>
      </Panel>
    </Ground>
  );
}

/** `POST /api/v1/logout`, then S1-01. A 401 means the session had already ended; lib/api sends that to /login itself. */
export function useSignOut() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: () => api.post('/api/v1/logout'),
    onSuccess: () => {
      queryClient.clear();
      fullPage.go('/login');
    },
  });
}

/** A failed sign-out: the session is still open, and the user must know it. */
export function SignOutFailed({ className }: { className?: string }) {
  const { t } = useTranslation();
  return (
    <Alert.Root role='alert' variant='lighter' status='error' size='small' className={className}>
      <Alert.Icon as={RiErrorWarningLine} />
      {t('shell.signOutFailed')}
    </Alert.Root>
  );
}
