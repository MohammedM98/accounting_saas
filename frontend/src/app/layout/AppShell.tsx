import { RiCloseLine, RiLockLine, RiMailLine, RiTimeLine, type RemixiconComponentType } from '@remixicon/react';
import { useMutation } from '@tanstack/react-query';
import { createContext, useContext, useEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, Navigate, Outlet, useLocation } from 'react-router';
import { BranchYearSwitch, BranchYearSwitchSkeleton, readBranchYear, type BranchYear } from '@/components/shared/layout/branch-year-switch';
import { Sidebar, SidebarSkeleton, type SidebarSubscription } from '@/components/shared/layout/sidebar';
import { TopBar, TopBarSkeleton } from '@/components/shared/layout/top-bar';
import { UserMenu } from '@/components/shared/layout/user-menu';
import * as Alert from '@/components/ui/alert';
import * as CompactButton from '@/components/ui/compact-button';
import * as Drawer from '@/components/ui/drawer';
import * as LinkButton from '@/components/ui/link-button';
import { api, ApiError } from '@/lib/api';
import { useActiveBranches } from '@/features/branches/api';
import { useFiscalYears, type FiscalYear } from '@/features/fiscal-years/api';
import { lastDays } from '@/lib/date';
import { can, holds, useMe, type Ability, type Me } from '@/lib/permissions';
import { ErrorPage } from '../errors/ErrorPage';
import { Content, Ground, Panel, SignOutFailed, useSignOut } from './frame';
import { homeOf } from './home';
import { navigationFor } from './navigation';

// The app shell (S1-06): the page ground, the sidebar on the start side, the content panel with the
// top bar, the banners and the page. It reads `GET /api/v1/me` (mocked by MSW until PK-01 serves it).

const TWO_FACTOR = '/account/two-factor';

/** The defaults the shell's switches set for every list, report and new document (S1-06 part 2). */
export type ShellDefaults = BranchYear & { filters: Record<string, string> };

const ShellDefaultsContext = createContext<ShellDefaults>({ branchId: null, yearId: null, filters: {} });

/** What a page reads to open filtered by the shell's branch and year, and to propose the branch. */
export function useShellDefaults(): ShellDefaults {
  return useContext(ShellDefaultsContext);
}

// One value per choice, so a page reading it re-renders only when the branch or year changes.
// Every list opens filtered by the branch and dated within the year (S1-06 part 2, conventions C4). A list
// whose endpoint caps the range (the audit log's 92 days) keeps its own dates and takes the branch only.
function DefaultsProvider({ branchId, yearId, year, children }: BranchYear & { year: FiscalYear | undefined; children: ReactNode }) {
  const from = year?.start_date;
  const to = year?.end_date;
  const value = useMemo<ShellDefaults>(() => {
    const filters: Record<string, string> = {};
    if (branchId !== null) filters['filter[branch_id]'] = String(branchId);
    if (from && to) Object.assign(filters, { 'filter[date_from]': from, 'filter[date_to]': to });
    return { branchId, yearId, filters };
  }, [branchId, yearId, from, to]);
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

type Guard = { ability?: Ability; platform?: boolean; write?: boolean };

/**
 * A route's guard (ui-prompts 1.4): the 403 page when the user may not open it, and for a form
 * route of a read-only company, the subscription-expired page. The platform owner opens only the
 * platform's routes, and a company user never those (SB-01).
 */
export function RequireAbility({ ability, platform = false, write = false, children }: Guard & { children: ReactNode }) {
  const { data: me } = useMe();
  // A form route of a read-only company is the subscription page of S1-14. One that was open while the
  // company could write stays when the subscription ends, so a refused save (423) keeps what was typed;
  // a renewal brings the form back. The router keys each form route, so this is per route (router.tsx).
  const readOnlyNow = Boolean(write && ability && me && !can(me, ability));
  const [wasWritable] = useState(() => Boolean(me) && !readOnlyNow);
  if (!me) return null;
  const allowed = platform ? me.user.is_platform_owner : !me.user.is_platform_owner && (!ability || holds(me, ability));
  if (!allowed) return <ErrorPage variant='forbidden' />;
  if (readOnlyNow && !wasWritable) return <ErrorPage variant='read_only' />;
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

// At most one of each, in this order (S1-06 part 1): read-only, trial days left, email not verified.
// A failed sign-out shows above them: the session is still open, and the user must know it.
function Banners({ me, signOutFailed }: { me: Me; signOutFailed: boolean }) {
  const { t } = useTranslation();
  const trialDays = me.subscription?.status === 'trial' ? me.subscription.trial_days_left : null;
  return (
    <>
      {signOutFailed && <SignOutFailed className='rounded-none px-4 sm:px-5' />}
      {me.read_only && (
        <Banner label={t('shell.banner.readOnly')} icon={RiLockLine} status='error'>
          {can(me, 'subscription.manage') && (
            <LinkButton.Root asChild variant='black' size='medium' underline>
              <Link to='/subscription'>{t('shell.banner.renew')}</Link>
            </LinkButton.Root>
          )}
        </Banner>
      )}
      {trialDays !== null && (
        <Banner label={t('shell.banner.trial', { count: trialDays })} icon={RiTimeLine} status='warning'>
          {/* S5-01's flow: the trial banner also leads to the subscription page, for the owner. */}
          {can(me, 'subscription.manage') && (
            <LinkButton.Root asChild variant='black' size='medium' underline>
              <Link to='/subscription'>{t('shell.banner.renew')}</Link>
            </LinkButton.Root>
          )}
        </Banner>
      )}
      {!me.user.email_verified_at && (
        <Banner label={t('shell.banner.unverified')} icon={RiMailLine} status='information'>
          <ResendLink />
        </Banner>
      )}
    </>
  );
}

/** The year that contains today in the company's time zone, else the latest open year (S1-06 part 2); the list is newest first. */
function defaultYear(years: FiscalYear[] | undefined, timezone: string | undefined): number | null {
  if (!years || !timezone) return null;
  const today = lastDays(1, timezone).to;
  return (years.find((y) => y.start_date <= today && today <= y.end_date) ?? years.find((y) => y.status === 'open'))?.id ?? null;
}

function subscriptionCard(me: Me): SidebarSubscription | null {
  if (me.read_only) return { kind: 'read_only' };
  if (me.subscription?.status === 'trial' && me.subscription.trial_days_left !== null) {
    return { kind: 'trial', daysLeft: me.subscription.trial_days_left };
  }
  return null;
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

export function AppShell() {
  const { t } = useTranslation();
  const { data: me, error, refetch, isFetching } = useMe();
  const location = useLocation();
  const signOut = useSignOut();
  const [drawerOpen, setDrawerOpen] = useState(false);
  // The drawer has no Radix trigger, so it gives focus back to the toggle that opened it itself.
  const opener = useRef<HTMLElement | null>(null);
  // Kept with its user id, so a choice never carries over to another user signing in.
  const [picked, setPicked] = useState<{ userId: number; choice: BranchYear } | null>(null);
  useSearchKey();
  // The active branches of the branch switch (decision 74): a company user's, never while the company
  // requires two-factor of a user who has none (S1-06 part 4), never the platform owner's.
  const blocked = me ? me.require_two_factor && !me.user.two_factor_enabled : true;
  const branches = useActiveBranches(Boolean(me && !me.user.is_platform_owner && !blocked));
  // The years of the year switch, newest first; hidden while the company has none (PK-00 point 3).
  const fiscalYears = useFiscalYears(Boolean(me && !me.user.is_platform_owner && !blocked));
  const yearList = fiscalYears.data?.data.length ? fiscalYears.data.data : undefined;

  // The drawer closes when the page changes under it (Back too); a link in it closes it wherever it leads, below.
  const [drawerPath, setDrawerPath] = useState(location.pathname);
  if (drawerPath !== location.pathname) {
    setDrawerPath(location.pathname);
    setDrawerOpen(false);
  }

  if (!me) {
    // A 401 is on its way to /login (lib/api); anything else shows the failure with retry.
    if (error && !(error instanceof ApiError && error.status === 401)) {
      return <ErrorPage error={error} plain onRetry={() => void refetch()} retrying={isFetching} />;
    }
    return <ShellSkeleton />;
  }

  const userMenu = <UserMenu name={me.user.name} role={me.user.role?.name_ar ?? null} onSignOut={() => signOut.mutate()} />;

  // The company requires two-factor and the user has none: only the two-factor tab and sign-out,
  // with no other call (S1-06 part 4, SB-07).
  if (me.require_two_factor && !me.user.two_factor_enabled) {
    if (location.pathname !== TWO_FACTOR) return <Navigate to={TWO_FACTOR} replace />;
    return (
      <Ground>
        <Panel alone>
          <TopBar companyName={me.company?.name ?? null} userMenu={userMenu} />
          {signOut.isError && <SignOutFailed className='rounded-none px-4 sm:px-5' />}
          <Content>
            <Outlet />
          </Content>
        </Panel>
      </Ground>
    );
  }

  const company = !me.user.is_platform_owner;
  const switchProps = {
    userId: me.user.id,
    branches: company ? branches.data : undefined,
    years: company ? yearList : undefined,
    defaultBranchId: me.user.branch_id,
    defaultYearId: defaultYear(yearList, me.company?.timezone),
  };
  // A picked branch or year that has left the list since (a branch switched off on S1-11, a year deleted
  // on S2-04) gives way to the stored choice, checked again.
  const pickedBranch = picked?.choice.branchId;
  const pickedYear = picked?.choice.yearId;
  const stillListed =
    (pickedBranch === null || pickedBranch === undefined || !switchProps.branches || switchProps.branches.some((b) => b.id === pickedBranch)) &&
    (pickedYear === null || pickedYear === undefined || !switchProps.years || switchProps.years.some((y) => y.id === pickedYear));
  const choice = picked?.userId === me.user.id && stillListed ? picked.choice : readBranchYear(me.user.id, switchProps);
  const onSwitch = (next: BranchYear) => setPicked({ userId: me.user.id, choice: next });
  // Both copies (top bar, drawer) start again from the stored choice whenever it changes.
  const switchKey = `${choice.branchId}-${choice.yearId}`;
  const hasSwitches = Boolean(switchProps.branches ?? switchProps.years);
  // Holds the switch's place until both the branches and the years have answered, so the top bar does
  // not jump (nor the switch start again) when one comes after the other.
  const switchesLoading = Boolean(company) && (branches.isLoading || fiscalYears.isLoading);
  const switchSlot = (className?: string) =>
    switchesLoading ? (
      <BranchYearSwitchSkeleton withYear={fiscalYears.isLoading || Boolean(switchProps.years)} />
    ) : (
      hasSwitches && <BranchYearSwitch key={switchKey} {...switchProps} onChange={onSwitch} className={className} />
    );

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
          // The link of the current page, or of the same path under another query ("العملاء", "الموردون"), too.
          onClick={(event) => event.target instanceof Element && event.target.closest('a') && setDrawerOpen(false)}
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
            header={switchSlot('flex-wrap')}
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
          switches={switchSlot()}
          userMenu={userMenu}
        />
        <Banners me={me} signOutFailed={signOut.isError} />
        <Content>
          <DefaultsProvider branchId={choice.branchId} yearId={choice.yearId} year={yearList?.find((y) => y.id === choice.yearId)}>
            <Outlet />
          </DefaultsProvider>
        </Content>
      </Panel>
    </Ground>
  );
}
