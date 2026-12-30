import { RiErrorWarningLine } from '@remixicon/react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import * as Alert from '@/components/ui/alert';
import { ApiError } from '@/lib/api';

// The message at the top of a refused public form (S1-01 to S1-05): offline, a 429 with the minutes from
// `Retry-After`, or the server's own message; anything else is the unexpected error.

/** Whole minutes to wait, from `Retry-After` in seconds; at least one. */
export function minutes(seconds: number): number {
  return Math.max(1, Math.ceil(seconds / 60));
}

/** `children`, when given, says it instead (S1-01's `account_locked`). */
export function FailureAlert({ error, children }: { error: unknown; children?: ReactNode }) {
  const { t } = useTranslation();
  let text: ReactNode = children ?? t('errors.server.title');
  if (!children && error instanceof ApiError) {
    if (error.status === 0) {
      text = (
        <span className='flex flex-col'>
          <span>{t('errors.offline.title')}</span>
          <span>{t('errors.offline.text')}</span>
        </span>
      );
    } else if (error.code === 'too_many_attempts' && error.retryAfter !== null) {
      text = t('auth.tooMany', { count: minutes(error.retryAfter) });
    } else if (error.message) {
      text = error.message;
    }
  }
  return (
    <Alert.Root role='alert' variant='lighter' status='error' size='small'>
      <Alert.Icon as={RiErrorWarningLine} />
      {text}
    </Alert.Root>
  );
}

/** A refused document form: the server's message, then what it says of fields the form has no place for. */
export function RefusalAlert({ error, rest }: { error: unknown; rest: string[] }) {
  const lines = [...(error instanceof ApiError && error.message ? [error.message] : []), ...rest];
  return (
    <FailureAlert error={error}>
      {rest.length > 0 ? (
        <span className='flex flex-col gap-1'>
          {lines.map((text) => (
            <span key={text}>{text}</span>
          ))}
        </span>
      ) : undefined}
    </FailureAlert>
  );
}
