import { RiCloseLine, RiErrorWarningLine, RiLockLine, RiMailLine, RiTimeLine, type RemixiconComponentType } from '@remixicon/react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { createContext, useContext, useEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, Navigate, Outlet, useLocation } from 'react-router';
import { BranchYearSwitch, readBranchYear, type BranchYear, type SwitchOption } from '@/components/shared/layout/branch-year-switch';
import { Sidebar, SidebarSkeleton, type SidebarSubscription } from '@/components/shared/layout/sidebar';
import { TopBar, TopBarSkeleton } from '@/components/shared/layout/top-bar';
import { UserMenu } from '@/components/shared/layout/user-menu';
import * as Alert from '@/components/ui/alert';
import * as Button from '@/components/ui/button';
import * as CompactButton from '@/components/ui/compact-button';
import * as Drawer from '@/components/ui/drawer';
import * as LinkButton from '@/components/ui/link-button';
import { api, ApiError, navigation as fullPage } from '@/lib/api';
import { can, holds, useMe, type Ability, type Me } from '@/lib/permissions';
import { homeOf } from './home';
import { navigationFor } from './navigation';

// The app shell (S1-06): the page ground, the sidebar on the start side, the content panel with the
// top bar, the banners and the page. It reads `GET /api/v1/me` (mocked by MSW until PK-01 serves it).

const TWO_FACTOR = '/account/two-factor';

/** The lists of the switches; each is absent until its endpoint exists (PK-03 branches, PK-04 years). */
export type SwitchLists = { branches?: SwitchOption[]; years?: SwitchOption[] };

/** The defaults the shell's switches set for every list, report and new document (S1-06 part 2). */
export type ShellDefaults = BranchYear & { filters: Record<string, string> };

const ShellDefaultsContext = createContext<ShellDefaults>({ branchId: null, yearId: null, filters: {} });

/** What a page reads to open filtered by the shell's branch and year, and to propose the branch. */
export function useShellDefaults(): ShellDefaults {
  return useContext(ShellDefaultsContext);
}

// One value per choice, so a page reading it re-renders only when the branch or year changes.
// The year's date range joins `filters` when the year list carries its dates (PK-04).
function DefaultsProvider({ branchId, yearId, children }: BranchYear & { children: ReactNode }) {
  const value = useMemo<ShellDefaults>(
    () => ({ branchId, yearId, filters: branchId === null ? {} : ({ 'filter[branch_id]': String(branchId) } as Record<string, string>) }),
    [branchId, yearId],
  );
  return <ShellDefaultsContext.Provider value={value}>{children}</ShellDefaultsContext.Provider>;
}

// `/` focuses the current page's search field (S1-06 part 7), unless the user is typing.
function useSearchKey() {
  useEffect(() => {
    const onKey = (event: KeyboardEvent) => {
      if (event.key !== '/' || event.ctrlKey || event.metaKey || event.altKey) return;
      if (event.target instanceof Element && event.target.closest('input, textarea, select, [contenteditable="true"]')) return;
      const search = document.querySelector<HTMLElement>('#content [data-page-search]');
      if (!search) return;
      event.preventDefault();
      search.focus();
    };
    document.addEventListener('keydown', onKey);
    return () => document.removeEventListener('keydown', onKey);
  }, []);
}

function useSignOut() {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: () => api.post('/api/v1/logout'),
    onSuccess: () => {
      queryClient.clear();
      fullPage.go('/login');
    },
    // A 401 means the session had already ended; lib/api sends that to /login itself.
  });
}

/** A centred block in the content area. PK-00-P4-08 replaces it with the S1-14 variants on `StateBlock`. */
function Notice({ icon: Icon, title, text, children }: { icon: RemixiconComponentType; title: string; text: string; children?: ReactNode }) {
  return (
    <div className='mx-auto flex max-w-md flex-col items-center gap-3 py-16 text-center'>
      <Icon className='size-8 text-text-soft-400' aria-hidden />
      <h1 className='text-title-h6 text-text-strong-950'>{title}</h1>
      <p className='text-pretty text-paragraph-sm text-text-sub-600'>{text}</p>
      {children && <div className='mt-2 flex flex-wrap justify-center gap-2'>{children}</div>}
    </div>
  );
}

function HomeButton({ me, label }: { me: Me; label?: string }) {
  const { t } = useTranslation();
  return (
    <Button.Root asChild variant='neutral' mode='stroke' size='small'>
      <Link to={homeOf(me)}>{label ?? t('shell.page.home')}</Link>
    </Button.Root>
  );
}

type Guard = { ability?: Ability; platform?: boolean; write?: boolean };

/**
 * A route's guard (ui-prompts 1.4): the 403 page when the user may not open it, and for a form
 * route of a read-only company, the subscription-expired page. The platform owner opens only the
 * platform's routes, and a company user never those (SB-01).
 */
export function RequireAbility({ ability, platform = false, write = false, children }: Guard & { children: ReactNode }) {
  const { t } = useTranslation();
  const { data: me } = useMe();
  if (!me) return null;
  const allowed = platform ? me.user.is_platform_owner : !me.user.is_platform_owner && (!ability || holds(me, ability));
  if (!allowed) {
    return (
      <Notice icon={RiLockLine} title={t('shell.page.forbidden')} text={t('shell.page.forbiddenText')}>
        <HomeButton me={me} />
      </Notice>
    );
  }
  if (write && ability && !can(me, ability)) {
    return (
      <Notice icon={RiTimeLine} title={t('shell.page.readOnly')} text={t('shell.page.readOnlyText')}>
        {can(me, 'subscription.manage') && (
          <Button.Root asChild variant='primary' mode='filled' size='small'>
            <Link to='/subscription'>{t('shell.banner.renew')}</Link>
          </Button.Root>
        )}
        <HomeButton me={me} label={t('shell.page.continue')} />
      </Notice>
    );
  }
  return children;
}

/** `/`: the user's home page (screens S1, point 12), keeping the query (`/?verified=1` from the email link). */
export function GoHome() {
  const { data: me } = useMe();
  const { search } = useLocation();
  return me ? <Navigate to={`${homeOf(me)}${search}`} replace /> : null;
}

function Banner({ label, icon, status, children }: { label: string; icon: RemixiconComponentType; status: 'error' | 'warning' | 'information'; children?: ReactNode }) {
  return (
    <Alert.Root role='status' aria-label={label} variant='lighter' status={status} size='small' className='rounded-none px-4 sm:px-5'>
      <Alert.Icon as={icon} />
      <div className='flex flex-wrap items-center gap-x-3 gap-y-1'>
        <span>{label}</span>
        {children}
      </div>
    </Alert.Root>
  );
}

function ResendLink() {
  const { t } = useTranslation();
  const resend = useMutation({ mutationFn: () => api.post('/api/v1/email/verification-notification') });
  if (resend.isSuccess) return <span>{t('shell.banner.sent')}</span>;
  return (
    <>
      <LinkButton.Root variant='black' size='medium' underline disabled={resend.isPending} onClick={() => resend.mutate()}>
        {t('shell.banner.resend')}
      </LinkButton.Root>
      {resend.isError && <span>{(resend.error instanceof ApiError && resend.error.message) || t('shell.banner.resendFailed')}</span>}
    </>
  );
}

function SignOutFailed() {
  const { t } = useTranslation();
  return (
    <Alert.Root role='alert' variant='lighter' status='error' size='small' className='rounded-none px-4 sm:px-5'>
      <Alert.Icon as={RiErrorWarningLine} />
      {t('shell.signOutFailed')}
    </Alert.Root>
  );
}

// At most one of each, in this order (S1-06 part 1): read-only, trial days left, email not verified.
// A failed sign-out shows above them: the session is still open, and the user must know it.
function Banners({ me, signOutFailed }: { me: Me; signOutFailed: boolean }) {
  const { t } = useTranslation();
  const trialDays = me.subscription?.status === 'trial' ? me.subscription.trial_days_left : null;
  return (
    <>
      {signOutFailed && <SignOutFailed />}
      {me.read_only && (
        <Banner label={t('shell.banner.readOnly')} icon={RiLockLine} status='error'>
          {can(me, 'subscription.manage') && (
            <LinkButton.Root asChild variant='black' size='medium' underline>
              <Link to='/subscription'>{t('shell.banner.renew')}</Link>
            </LinkButton.Root>
          )}
        </Banner>
      )}
      {trialDays !== null && <Banner label={t('shell.banner.trial', { count: trialDays })} icon={RiTimeLine} status='warning' />}
      {!me.user.email_verified_at && (
        <Banner label={t('shell.banner.unverified')} icon={RiMailLine} status='information'>
          <ResendLink />
        </Banner>
      )}
    </>
  );
}

function subscriptionCard(me: Me): SidebarSubscription | null {
  if (me.read_only) return { kind: 'read_only' };
  if (me.subscription?.status === 'trial' && me.subscription.trial_days_left !== null) {
    return { kind: 'trial', daysLeft: me.subscription.trial_days_left };
  }
  return null;
}

function Ground({ children }: { children: ReactNode }) {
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

// The raised white panel the page sits in, drawn once here (ui-prompts UI-3).
function Panel({ children }: { children: ReactNode }) {
  return (
    <div className='flex min-w-0 flex-1 flex-col p-2 lg:ps-0'>
      <div className='flex min-h-[calc(100dvh-1rem)] min-w-0 flex-col rounded-2xl bg-bg-white-0 shadow-regular-sm ring-1 ring-stroke-soft-200 ring-inset'>
        {children}
      </div>
    </div>
  );
}

function ShellSkeleton() {
  return (
    <Ground>
      <SidebarSkeleton className='sticky top-0 h-dvh max-lg:hidden' />
      <Panel>
        <TopBarSkeleton />
      </Panel>
    </Ground>
  );
}

function ShellFailure({ error, retry }: { error: unknown; retry: () => void }) {
  const { t } = useTranslation();
  const offline = error instanceof ApiError && error.status === 0;
  return (
    <Ground>
      <Panel>
        <main id='content' tabIndex={-1} className='flex-1 px-4 outline-none sm:px-5'>
          <Notice icon={RiErrorWarningLine} title={t(offline ? 'shell.page.offline' : 'shell.page.failed')} text={t('shell.page.failedText')}>
            <Button.Root variant='primary' mode='filled' size='small' onClick={retry}>
              {t('shell.page.retry')}
            </Button.Root>
          </Notice>
        </main>
      </Panel>
    </Ground>
  );
}

export function AppShell({ lists = {} }: { lists?: SwitchLists }) {
  const { t } = useTranslation();
  const { data: me, error, refetch } = useMe();
  const location = useLocation();
  const signOut = useSignOut();
  const [drawerOpen, setDrawerOpen] = useState(false);
  // The drawer has no Radix trigger, so it gives focus back to the toggle that opened it itself.
  const opener = useRef<HTMLElement | null>(null);
  // Kept with its user id, so a choice never carries over to another user signing in.
  const [picked, setPicked] = useState<{ userId: number; choice: BranchYear } | null>(null);
  useSearchKey();

  // The drawer closes when a link in it moves to another page.
  const [drawerPath, setDrawerPath] = useState(location.pathname);
  if (drawerPath !== location.pathname) {
    setDrawerPath(location.pathname);
    setDrawerOpen(false);
  }

  if (!me) {
    // A 401 is on its way to /login (lib/api); anything else shows the failure with retry.
    if (error && !(error instanceof ApiError && error.status === 401)) return <ShellFailure error={error} retry={() => void refetch()} />;
    return <ShellSkeleton />;
  }

  const userMenu = <UserMenu name={me.user.name} role={me.user.role?.name_ar ?? null} onSignOut={() => signOut.mutate()} />;

  // The company requires two-factor and the user has none: only the two-factor tab and sign-out,
  // with no other call (S1-06 part 4, SB-07).
  if (me.require_two_factor && !me.user.two_factor_enabled) {
    if (location.pathname !== TWO_FACTOR) return <Navigate to={TWO_FACTOR} replace />;
    return (
      <Ground>
        <Panel>
          <TopBar companyName={me.company?.name ?? null} userMenu={userMenu} />
          {signOut.isError && <SignOutFailed />}
          <main id='content' tabIndex={-1} className='flex-1 px-4 py-5 outline-none sm:px-5'>
            <Outlet />
          </main>
        </Panel>
      </Ground>
    );
  }

  const company = !me.user.is_platform_owner;
  const lists_ = company ? lists : {};
  const switchProps = {
    userId: me.user.id,
    branches: lists_.branches,
    years: lists_.years,
    defaultBranchId: me.user.branch_id,
    // The year that contains today, else the latest open year: worked out when the years carry dates (PK-04).
    defaultYearId: null,
  };
  const choice = picked?.userId === me.user.id ? picked.choice : readBranchYear(me.user.id, switchProps);
  const onSwitch = (next: BranchYear) => setPicked({ userId: me.user.id, choice: next });
  // Both copies (top bar, drawer) start again from the stored choice whenever it changes.
  const switchKey = `${choice.branchId}-${choice.yearId}`;
  const hasSwitches = Boolean(lists_.branches ?? lists_.years);

  const sidebar = {
    sections: navigationFor(me, t),
    subscription: subscriptionCard(me),
    subscriptionTo: can(me, 'subscription.manage') ? '/subscription' : undefined,
  };

  return (
    <Ground>
      <Sidebar {...sidebar} className='sticky top-0 h-dvh max-lg:hidden' />

      <Drawer.Root open={drawerOpen} onOpenChange={setDrawerOpen}>
        <Drawer.Content
          side='start'
          aria-describedby={undefined}
          className='max-w-72 bg-bg-weak-50'
          onCloseAutoFocus={(event) => {
            event.preventDefault();
            opener.current?.focus();
          }}
        >
          <Drawer.Title className='sr-only'>{t('shell.sidebar.label')}</Drawer.Title>
          <Drawer.Close asChild>
            <CompactButton.Root variant='ghost' size='large' aria-label={t('shell.drawer.close')} className='absolute end-3 top-4 z-10'>
              <CompactButton.Icon as={RiCloseLine} />
            </CompactButton.Root>
          </Drawer.Close>
          <Sidebar
            {...sidebar}
            className='w-full'
            header={hasSwitches && <BranchYearSwitch key={switchKey} {...switchProps} onChange={onSwitch} className='flex-wrap' />}
          />
        </Drawer.Content>
      </Drawer.Root>

      <Panel>
        <TopBar
          companyName={me.company?.name ?? null}
          onMenu={() => {
            opener.current = document.activeElement instanceof HTMLElement ? document.activeElement : null;
            setDrawerOpen(true);
          }}
          menuOpen={drawerOpen}
          switches={hasSwitches && <BranchYearSwitch key={switchKey} {...switchProps} onChange={onSwitch} />}
          userMenu={userMenu}
        />
        <Banners me={me} signOutFailed={signOut.isError} />
        <main id='content' tabIndex={-1} className='flex-1 px-4 py-5 outline-none sm:px-5'>
          <DefaultsProvider branchId={choice.branchId} yearId={choice.yearId}>
            <Outlet />
          </DefaultsProvider>
        </main>
      </Panel>
    </Ground>
  );
}
