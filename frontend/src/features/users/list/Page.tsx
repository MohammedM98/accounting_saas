import { RiAddLine, RiArrowLeftSLine } from '@remixicon/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useSearchParams } from 'react-router';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { DataTable } from '@/components/shared/data-table/data-table';
import { FilterBar, type FilterField } from '@/components/shared/filter-bar';
import { ListPage } from '@/components/shared/layout/list-page';
import { PageHeader } from '@/components/shared/page-header';
import { toast } from '@/components/shared/toast';
import * as Button from '@/components/ui/button';
import * as LinkButton from '@/components/ui/link-button';
import { ApiError } from '@/lib/api';
import { useCan } from '@/lib/permissions';
import { FailureAlert } from '@/features/auth/failure';
import { usersQueryKey, useRoles, useSetActive, type User } from './api';
import { userColumns } from './columns';

// S1-08 Users list (docs/screens/S1.md), the pattern screen for every list (plan B6, conventions C6):
// ListPage with PageHeader ("مستخدم جديد"), FilterBar (search, role, status, all in the address) and
// DataTable (server sort, pages, the row menu). Switching off asks first; switching on does not. A
// refused switch (`last_owner`, `plan_limit_reached`) is said at the top. A read-only company keeps the
// list and loses "مستخدم جديد" and the row menu (V-33). The F2 next step sits under the list.

const SOURCE = { queryKey: usersQueryKey, endpoint: '/api/v1/users' };

/** The address's list parameters, all cleared: "مسح التصفية" of the empty state. */
const LIST_PARAMS = /^(search|filter\[[a-z_]+\])$/;

export function UsersListPage() {
  const { t } = useTranslation();
  const can = useCan();
  const roles = useRoles();
  const [, setAddress] = useSearchParams();
  const setActive = useSetActive();
  const [asking, setAsking] = useState<User | null>(null);

  const manage = can('users.manage');
  const switchOn = (user: User) =>
    setActive.mutate({ user, active: true }, { onSuccess: () => toast.show({ message: t('users.list.activated', { name: user.name }) }) });
  const columns = userColumns(manage ? { off: setAsking, on: switchOn, busy: setActive.isPending } : null);

  const fields: FilterField[] = [
    { kind: 'search', label: 'users.list.search' },
    { kind: 'select', name: 'role_id', label: 'users.list.role', options: (roles.data ?? []).map((role) => ({ value: String(role.id), label: role.name_ar })) },
    {
      kind: 'select',
      name: 'is_active',
      label: 'users.list.status',
      options: [
        { value: '1', label: 'status.user.active' },
        { value: '0', label: 'status.user.inactive' },
      ],
    },
  ];

  const clear = () =>
    setAddress(
      (current) => {
        const next = new URLSearchParams(current);
        for (const name of [...next.keys()]) if (LIST_PARAMS.test(name)) next.delete(name);
        return next;
      },
      { replace: true },
    );

  // A refused switch on (from the row menu) at the top; the dialog says its own failure.
  const failure = setActive.error && !asking ? setActive.error : null;

  return (
    <ListPage
      header={<PageHeader title={t('users.list.title')} mainAction={manage ? { label: t('users.list.new'), icon: RiAddLine, href: '/users/new' } : undefined} />}
      message={failure && <FailureAlert error={failure} />}
      toolbar={<FilterBar fields={fields} />}
      table={
        <div className='flex flex-col gap-4'>
          <DataTable<User>
            caption='users.list.caption'
            columns={columns}
            source={SOURCE}
            defaultSort='name'
            urlFilters
            rowHref={(user) => `/users/${user.id}/edit`}
            empty={{
              text: 'users.list.empty',
              action: (
                <Button.Root variant='neutral' mode='stroke' size='small' onClick={clear}>
                  {t('filters.clear')}
                </Button.Root>
              ),
            }}
          />
          {can('data.import') && (
            <LinkButton.Root variant='primary' size='medium' asChild className='self-start'>
              <Link to='/import'>
                {t('users.list.nextStep')}
                {/* Forward in a right-to-left page; the app has no left-to-right page. */}
                <LinkButton.Icon as={RiArrowLeftSLine} />
              </Link>
            </LinkButton.Root>
          )}
          <ConfirmDialog
            open={asking !== null}
            onOpenChange={(open) => {
              if (open) return;
              setAsking(null);
              setActive.reset();
            }}
            title={t('users.list.deactivateTitle', { name: asking?.name ?? '' })}
            body={t('users.list.deactivateBody')}
            confirmLabel={t('users.list.deactivate')}
            tone='error'
            onConfirm={async () => {
              const user = asking!;
              await setActive.mutateAsync({ user, active: false });
              toast.show({ message: t('users.list.deactivated', { name: user.name }) });
            }}
            error={setActive.error instanceof ApiError && setActive.error.status !== 0 ? setActive.error.message : undefined}
          />
        </div>
      }
    />
  );
}
