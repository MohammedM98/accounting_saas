import { RiErrorWarningLine, RiLockLine, RiSignpostLine, RiTimeLine, RiWifiOffLine, type RemixiconComponentType } from '@remixicon/react';
import { useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { isRouteErrorResponse, Link, useLocation, useNavigate } from 'react-router';
import { StateBlock } from '@/components/shared/state-block';
import * as Alert from '@/components/ui/alert';
import * as Button from '@/components/ui/button';
import { ApiError } from '@/lib/api';
import { formatDate, formatMoment } from '@/lib/date';
import { can, meQueryKey, type Me } from '@/lib/permissions';
import { homeOf } from '../layout/home';
import { PlainPage, useSignOut } from '../layout/frame';

// The error pages (S1-14): one centred block in place of the page that failed, inside the shell, or
// on a plain page when the shell itself could not load. They have no URL of their own.

export type ErrorVariant = 'forbidden' | 'not_found' | 'server' | 'offline' | 'read_only';

/** Which variant a failed load shows (S1-14 part 1). */
export function variantOf(error: unknown): ErrorVariant {
  const status = error instanceof ApiError ? error.status : isRouteErrorResponse(error) ? error.status : null;
  if (status === null) {
    // A page whose code could not be fetched: offline when the browser says so, else unexpected.
    return typeof navigator !== 'undefined' && !navigator.onLine ? 'offline' : 'server';
  }
  if (status === 0) return 'offline';
  if (status === 403) return 'forbidden';
  if (status === 404) return 'not_found';
  if (status === 423) return 'read_only';
  return 'server';
}

const icons: Record<ErrorVariant, RemixiconComponentType> = {
  forbidden: RiLockLine,
  not_found: RiSignpostLine,
  server: RiErrorWarningLine,
  offline: RiWifiOffLine,
  read_only: RiTimeLine,
};

// The date the subscription ended: the paid period's end, else the trial's (S1-14 part 2). A value
// in neither form leaves the variant's own text, so the page never fails on it.
function endedOn(me: Me | undefined): string | null {
  const ended = me?.subscription?.current_period_ends_at ?? me?.subscription?.trial_ends_at;
  if (!ended) return null;
  try {
    return /^\d{4}-\d{2}-\d{2}$/.test(ended) ? formatDate(ended) : formatMoment(ended).slice(0, 10);
  } catch {
    return null;
  }
}

type ErrorPageProps = {
  /** The variant; worked out from `error` when not given. */
  variant?: ErrorVariant;
  /** The failed response: its code is shown for support, and `company_blocked` changes the 403. */
  error?: unknown;
  /** "إعادة المحاولة" (500 and offline): the request that failed, again. */
  onRetry?: () => void;
  retrying?: boolean;
  /** A page without the sidebar, when the shell itself could not load. */
  plain?: boolean;
};

export function ErrorPage({ variant, error, onRetry, retrying = false, plain = false }: ErrorPageProps) {
  const { t } = useTranslation();
  const navigate = useNavigate();
  const location = useLocation();
  const signOut = useSignOut();
  // The signed-in user, read from the shell's answer without asking again: for the home page, the
  // end date and "تجديد الاشتراك". Absent on a plain page, when `/me` itself failed.
  const me = useQueryClient().getQueryData<{ data: Me }>(meQueryKey)?.data;
  const kind = variant ?? variantOf(error);
  const apiError = error instanceof ApiError ? error : null;
  // A 401 is already on its way to /login (lib/api).
  if (apiError?.status === 401) return null;

  const code = apiError?.code ?? '';
  const blocked = kind === 'forbidden' && code === 'company_blocked';
  const home = me ? homeOf(me) : '/';
  // The first button is the main one (S1-14 part 7); the others are outlined.
  const mode = (main: boolean) => (main ? ({ variant: 'primary', mode: 'filled' } as const) : ({ variant: 'neutral', mode: 'stroke' } as const));

  const back = (
    <Button.Root key='back' {...mode(true)} size='medium' onClick={() => void (location.key === 'default' ? navigate(home) : navigate(-1))}>
      {t('errors.actions.back')}
    </Button.Root>
  );
  const homeLink = (main: boolean, label = t('errors.actions.home')) => (
    <Button.Root key='home' asChild {...mode(main)} size='medium'>
      <Link to={home}>{label}</Link>
    </Button.Root>
  );
  const renew = me && can(me, 'subscription.manage');

  // On a plain page the shell itself failed: its links lead back to the same failure, so the way on
  // is the retry (or, for a blocked company, signing out).
  const retryable = plain ? !blocked : kind === 'server' || kind === 'offline';
  const actions = plain && !blocked ? [] : {
    forbidden: blocked
      ? [
          <Button.Root key='sign-out' {...mode(true)} size='medium' disabled={signOut.isPending} aria-busy={signOut.isPending} onClick={() => signOut.mutate()}>
            {t('errors.actions.signOut')}
          </Button.Root>,
        ]
      : [back, homeLink(false)],
    not_found: [back, homeLink(false)],
    server: [homeLink(!onRetry)],
    offline: [],
    read_only: [
      renew && (
        <Button.Root key='renew' asChild {...mode(true)} size='medium'>
          <Link to='/subscription'>{t('errors.actions.renew')}</Link>
        </Button.Root>
      ),
      homeLink(!renew, t('errors.actions.continue')),
    ],
  }[kind];

  const ended = kind === 'read_only' ? endedOn(me) : null;
  const block = (
    <StateBlock
      state='error'
      icon={icons[kind]}
      title={blocked ? apiError?.message || t('errors.blocked.title') : t(`errors.${kind}.title`)}
      message={ended ? t('errors.read_only.ended', { date: ended }) : t(blocked ? 'errors.blocked.text' : `errors.${kind}.text`)}
      // A 500 and a failed connection carry no code of their own (rules section 6).
      code={kind === 'server' || kind === 'offline' ? undefined : code || undefined}
      onRetry={retryable ? onRetry : undefined}
      retrying={retrying}
      actions={actions.length > 0 ? actions : undefined}
      focusTitle
    />
  );
  const page = (
    <>
      {signOut.isError && (
        <Alert.Root role='alert' variant='lighter' status='error' size='small'>
          <Alert.Icon as={RiErrorWarningLine} />
          {t('shell.signOutFailed')}
        </Alert.Root>
      )}
      {block}
    </>
  );
  return plain ? <PlainPage>{page}</PlainPage> : page;
}

/**
 * A save that failed (S1-14 part 1): the page is not replaced. The message shows at the top of the
 * form, every typed value stays, and "حفظ" works again. A `409` or `423` shows its own message.
 */
export function SaveError({ error }: { error: unknown }) {
  const { t } = useTranslation();
  const offline = error instanceof ApiError && error.status === 0;
  const answered = error instanceof ApiError && error.status > 0 && error.status < 500 ? error.message : '';
  const message = offline ? t('errors.save.offline') : answered || t('errors.save.server');
  return (
    <Alert.Root role='alert' variant='lighter' status='error' size='small'>
      <Alert.Icon as={RiErrorWarningLine} />
      {message}
    </Alert.Root>
  );
}
