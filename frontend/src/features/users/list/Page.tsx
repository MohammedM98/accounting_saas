import { RiAddLine, RiArrowLeftSLine } from '@remixicon/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useSearchParams } from 'react-router';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { isFilterParam } from '@/components/shared/data-table/columns';
import { DataTable } from '@/components/shared/data-table/data-table';
import { rowOrFirst } from '@/components/shared/data-table/row-focus';
import { FilterBar, type FilterField } from '@/components/shared/filter-bar';
import { ListPage } from '@/components/shared/layout/list-page';
import { PageHeader } from '@/components/shared/page-header';
import { toast } from '@/components/shared/toast';
import * as Button from '@/components/ui/button';
import * as LinkButton from '@/components/ui/link-button';
import { ApiError } from '@/lib/api';
import { useCan } from '@/lib/permissions';
import { FailureAlert } from '@/features/auth/failure';
import { useRoles } from '@/features/roles/api';
import { usersQueryKey, useSetActive, type User } from './api';
import { userColumns } from './columns';

// S1-08 Users list (docs/screens/S1.md), the pattern screen for every list (plan B6, conventions C6):
// ListPage with PageHeader ("مستخدم جديد"), FilterBar (search, role, status, all in the address) and
// DataTable (server sort, pages, the row menu). Switching off asks first; switching on does not. A
// refused switch (`last_owner`, `plan_limit_reached`) is said at the top. A read-only company keeps the
// list and loses "مستخدم جديد" and the row menu (V-33). The F2 next step sits under the list.

const SOURCE = { queryKey: usersQueryKey, endpoint: '/api/v1/users' };

export function UsersListPage() {
  const { t } = useTranslation();
  const can = useCan();
  const roles = useRoles();
  const [, setAddress] = useSearchParams();
  const setActive = useSetActive();
  // The question stays while its dialog closes, so the closing dialog keeps its words and the focus its row.
  const [asking, setAsking] = useState<{ user: User; open: boolean } | null>(null);

  const manage = can('users.manage');
  // A choice made while a switch runs is ignored, so each switch has its own answer; the menus stay in place.
  const switchOn = (user: User) =>
    !setActive.isPending &&
    setActive.mutate({ user, active: true }, { onSuccess: () => toast.show({ message: t('users.list.activated', { name: user.name }) }) });
  const switchOff = (user: User) => !setActive.isPending && setAsking({ user, open: true });
  const columns = userColumns(manage ? { off: switchOff, on: switchOn } : null);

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
        for (const name of [...next.keys()]) if (isFilterParam(name)) next.delete(name);
        return next;
      },
      { replace: true },
    );

  // A refused switch on (from the row menu) at the top; the dialog says its own failure.
  const failure = setActive.error && !asking?.open ? setActive.error : null;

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
            // In a read-only company S1-09 sends the row to the subscription page (S1-09 part 4).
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
                <LinkButton.Icon as={RiArrowLeftSLine} aria-hidden />
              </Link>
            </LinkButton.Root>
          )}
          <ConfirmDialog
            open={asking?.open === true}
            onOpenChange={(open) => {
              if (open) return;
              setAsking((question) => question && { ...question, open: false });
              setActive.reset();
            }}
            title={t('users.list.deactivateTitle', { name: asking?.user.name ?? '' })}
            body={t('users.list.deactivateBody')}
            confirmLabel={t('users.list.deactivate')}
            tone='error'
            onConfirm={async () => {
              const { user } = asking!;
              await setActive.mutateAsync({ user, active: false });
              toast.show({ message: t('users.list.deactivated', { name: user.name }) });
            }}
            error={setActive.error instanceof ApiError && setActive.error.status !== 0 ? setActive.error.message : undefined}
            returnFocus={() => rowOrFirst(t('users.list.caption'), asking?.user.id)}
          />
        </div>
      }
    />
  );
}
