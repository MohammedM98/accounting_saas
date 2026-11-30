import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { navigationFor } from '@/app/layout/navigation';
import { Content, Ground, Panel } from '@/app/layout/frame';
import { Sidebar } from '@/components/shared/layout/sidebar';
import { TopBar } from '@/components/shared/layout/top-bar';
import { UserMenu } from '@/components/shared/layout/user-menu';
import * as SegmentedControl from '@/components/ui/segmented-control';
import { meAnswers } from '@/test/mocks/me';

// The frame of the foundation dev pages (PK-00-P4-09): the shell's ground, sidebar, panel and top bar
// with the owner's placeholder answer of `GET /api/v1/me`, so each foundation is seen where it will
// live. The shell itself is not used: it reads the API, and these pages run without one.

const me = meAnswers.owner.data;

export function DevFrame({ children }: { children: ReactNode }) {
  const { t } = useTranslation();
  return (
    <Ground>
      <Sidebar sections={navigationFor(me, t)} subscription={{ kind: 'trial', daysLeft: 9 }} className='sticky top-0 h-dvh max-lg:hidden' />
      <Panel>
        <TopBar companyName={me.company?.name ?? null} userMenu={<UserMenu name={me.user.name} role={me.user.role?.name_ar ?? null} onSignOut={() => {}} />} />
        <Content>{children}</Content>
      </Panel>
    </Ground>
  );
}

/** A placeholder page heading until `PageHeader` (PK-00-P4-13): the title, its line, the actions at the end. */
export function DevHeader({ title, line, actions }: { title: string; line?: string; actions?: ReactNode }) {
  return (
    <div className='flex flex-wrap items-center justify-between gap-3'>
      <div className='flex min-w-0 flex-col gap-1'>
        <h1 className='text-title-h6 text-text-strong-950'>{title}</h1>
        {line && <p className='text-paragraph-sm text-text-sub-600'>{line}</p>}
      </div>
      {actions && <div className='flex flex-wrap items-center gap-2'>{actions}</div>}
    </div>
  );
}

export type DevState = 'data' | 'loading' | 'empty' | 'error' | 'readOnly' | 'selected' | 'saving' | 'unsaved' | 'failed' | 'reversed';

/** The state a dev page shows, kept in `?state=` so each one has its own address for the screenshots. */
export function useDevState<S extends DevState>(states: readonly S[]): [S, ReactNode] {
  const { t } = useTranslation();
  const [params, setParams] = useSearchParams();
  const asked = params.get('state') as S | null;
  const state = asked && states.includes(asked) ? asked : states[0]!;
  const picker = (
    <div className='flex flex-col gap-2 border-b border-dashed border-stroke-sub-300 pb-4'>
      <p className='text-paragraph-xs text-text-soft-400'>{t('dev.foundations.note')}</p>
      <SegmentedControl.Root value={state} onValueChange={(value) => setParams({ state: value }, { replace: true })}>
        <SegmentedControl.List aria-label={t('dev.foundations.state.label')} className='w-fit max-w-full auto-cols-max overflow-x-auto'>
          {states.map((option) => (
            <SegmentedControl.Trigger key={option} value={option} className='px-3'>
              {t(`dev.foundations.state.${option as DevState}`)}
            </SegmentedControl.Trigger>
          ))}
        </SegmentedControl.List>
      </SegmentedControl.Root>
    </div>
  );
  return [state, picker];
}
