import { RiLogoutBoxRLine } from '@remixicon/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { DataTable, type Column } from '@/components/shared/data-table/data-table';
import { FormSection } from '@/components/shared/layout/form-page';
import { toast } from '@/components/shared/toast';
import * as Button from '@/components/ui/button';
import { ApiError } from '@/lib/api';
import { FailureAlert } from '../auth/failure';
import { sessionsQueryKey, useEndSessions, type Session } from './api';
import type { TabParts } from './Page';

// The sessions tab of S1-07: a DataTable of the user's live sessions (the current one first and marked),
// "إنهاء" in the row menu of every other row, and "إنهاء كل الجلسات الأخرى" above it after a
// ConfirmDialog. The list is short and whole (at most 50, no `meta`): no pager. It stays in a read-only
// company (V-33, owner's decision 3). A session ended meanwhile (404) is said at the top, and the list is
// read again after every end, whatever its answer.

const SOURCE = { queryKey: sessionsQueryKey, endpoint: '/api/v1/me/sessions' };

export function useSessionsTab(): TabParts {
  const { t } = useTranslation();
  const end = useEndSessions();
  const [asking, setAsking] = useState(false);

  const endOne = (row: Session) =>
    end.mutate(row.id, {
      onSuccess: () => toast.show({ message: t('account.sessions.ended') }),
    });

  // The phone's card shows the first three columns: the device, the last activity and the mark.
  const columns: Column<Session>[] = [
    { key: 'device', header: 'account.sessions.device', type: 'text', width: 'fill' },
    { key: 'last_activity', header: 'account.sessions.lastActivity', type: 'moment' },
    { key: 'is_current', header: 'account.sessions.current', type: 'status', status: 'session' },
    { key: 'ip_address', header: 'account.sessions.ip', type: 'code' },
    {
      key: 'actions',
      header: 'account.sessions.actions',
      type: 'actions',
      // Nothing to choose while an end is running, so each end has its own answer.
      actions: (row) => (row.is_current || end.isPending ? [] : [{ key: 'end', label: 'account.sessions.end', icon: RiLogoutBoxRLine, mirror: true, tone: 'error', onSelect: endOne }]),
    },
  ];

  // A failed "إنهاء" (one row) at the top; the dialog says its own failure.
  const failure = end.error && !asking ? end.error : null;
  const message = failure && <FailureAlert error={failure} />;

  const body = (
    <FormSection title={t('account.sessions.title')} line={t('account.sessions.line')}>
      <div className='flex justify-start'>
        <Button.Root type='button' variant='error' mode='stroke' size='small' onClick={() => setAsking(true)}>
          {t('account.sessions.endOthers')}
        </Button.Root>
      </div>
      <DataTable<Session> caption='account.sessions.caption' columns={columns} source={SOURCE} empty={{ text: 'account.sessions.empty' }} />
      <ConfirmDialog
        open={asking}
        onOpenChange={(open) => {
          setAsking(open);
          if (!open) end.reset();
        }}
        title={t('account.sessions.endOthersTitle')}
        body={t('account.sessions.endOthersBody')}
        confirmLabel={t('account.sessions.endOthersConfirm')}
        tone='error'
        onConfirm={async () => {
          await end.mutateAsync(null);
          toast.show({ message: t('account.sessions.endedOthers') });
        }}
        error={end.error instanceof ApiError && end.error.status !== 0 ? end.error.message : undefined}
      />
    </FormSection>
  );

  return { body, message, onSubmit: (event) => event.preventDefault() };
}
