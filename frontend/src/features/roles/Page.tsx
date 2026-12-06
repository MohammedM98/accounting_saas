import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { CheckMatrix } from '@/components/shared/data-table/check-matrix';
import { ListPage } from '@/components/shared/layout/list-page';
import { PageHeader } from '@/components/shared/page-header';
import { StateBlock } from '@/components/shared/state-block';
import * as LinkButton from '@/components/ui/link-button';
import { holds, useMe, type Ability, type RoleKey } from '@/lib/permissions';
import { useRoles, type Role } from './api';

// S1-10 Roles and what each may do (docs/screens/S1.md), read-only: a row per ability of conventions
// C5 under four headings (decision 60), drawn by CheckMatrix on ListPage (decision 61), a column per role, each cell "نعم" with a check or "—". The
// header of each role shows its active users, linked to S1-08 filtered by the role for a user who may
// open that list. A phone shows one card per role with what it may do. Nothing here changes a role
// (plan A9): there is no write route.

const ROLE_ORDER: RoleKey[] = ['owner', 'accountant', 'data_entry', 'viewer'];

// The abilities in the order of conventions C5, grouped under S1-10's four headings (decision 60).
const GROUPS: [string, Ability[]][] = [
  ['system', ['users.manage', 'roles.view', 'branches.manage', 'settings.manage', 'subscription.manage', 'data.export', 'audit.view', 'data.import']],
  [
    'accounting',
    [
      'accounts.manage',
      'cost-centers.manage',
      'currencies.manage',
      'periods.manage',
      'periods.lock',
      'taxes.manage',
      'journal.create',
      'journal.post',
      'journal.reverse',
      'accounts.view',
      'journal.view',
    ],
  ],
  [
    'trade',
    [
      'cash-accounts.manage',
      'vouchers.reverse',
      'partners.manage',
      'invoices.create',
      'invoices.approve',
      'vouchers.create',
      'vouchers.post',
      'cheques.manage',
      'partners.view',
      'invoices.view',
      'vouchers.view',
      'cheques.view',
    ],
  ],
  ['reports', ['reports.view']],
];

/** The role's active users; a link to S1-08 filtered by the role when the user may open that list. */
function UsersCount({ role, linked }: { role: Role; linked: boolean }) {
  const { t } = useTranslation();
  const text = t('roles.users', { count: role.users_count });
  if (!linked) return <span>{text}</span>;
  const to = `/users?${new URLSearchParams({ 'filter[role_id]': String(role.id) }).toString()}`;
  return (
    <LinkButton.Root variant='primary' size='small' underline asChild>
      <Link to={to} aria-label={t('roles.usersOf', { role: role.name_ar, users: text })}>
        {text}
      </Link>
    </LinkButton.Root>
  );
}

export function RolesPage() {
  const { t } = useTranslation();
  const me = useMe();
  const roles = useRoles();
  // The count opens S1-08, which needs `users.manage`; reading the list stays open to a read-only company.
  const linked = holds(me.data, 'users.manage');
  const ordered = roles.data && ROLE_ORDER.flatMap((key) => roles.data.filter((role) => role.key === key));

  return (
    <ListPage
      header={<PageHeader title={t('roles.title')} line={t('roles.line')} />}
      table={
        // A failed background read keeps the matrix already shown.
        !ordered && roles.error ? (
        <StateBlock state='error' message={t('roles.error')} onRetry={() => void roles.refetch()} retrying={roles.isFetching} />
      ) : !ordered ? (
        <StateBlock state='loading' shape='table' />
      ) : (
        <CheckMatrix
          label={t('roles.title')}
          rowHeader={t('roles.ability')}
          columns={ordered.map((role) => ({ key: role.id, title: role.name_ar, extra: <UsersCount role={role} linked={linked} /> }))}
          groups={GROUPS.map(([group, abilities]) => ({
            key: group,
            title: t(`roles.groups.${group}`),
            rows: abilities.map((ability) => ({ key: ability, label: t(`roles.abilities.${ability}`), cells: ordered.map((role) => role.abilities.includes(ability)) })),
          }))}
        />
      )
      }
    />
  );
}
