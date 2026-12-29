import { RiAddLine } from '@remixicon/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { isFilterParam } from '@/components/shared/data-table/columns';
import { DataTable } from '@/components/shared/data-table/data-table';
import { rowOrFirst } from '@/components/shared/data-table/row-focus';
import { FilterBar, type FilterField } from '@/components/shared/filter-bar';
import { ListPage } from '@/components/shared/layout/list-page';
import { PageHeader } from '@/components/shared/page-header';
import { toast } from '@/components/shared/toast';
import * as Button from '@/components/ui/button';
import { ApiError } from '@/lib/api';
import { useCan } from '@/lib/permissions';
import { FailureAlert } from '@/features/auth/failure';
import { branchesQueryKey, useBranchAction, type Branch, type BranchAction } from './api';
import { BranchDialog } from './BranchDialog';
import { branchColumns } from './columns';

// S1-11 Branches (docs/screens/S1.md) on the list pattern of S1-08: ListPage with PageHeader ("فرع
// جديد"), FilterBar (search, status, opening on "الكل", decision 74) and DataTable (server sort, pages,
// the row menu); a row, or "تعديل", opens the dialog form in place. Deleting asks first and says its
// refusal (`has_history`) in the dialog. A row action refused with `validation_failed` says the
// field's message in a toast, since the row has no field to show it beside; any other refusal shows
// at the top. A read-only company keeps the list and loses "فرع جديد" and the row menu (V-33).

const SOURCE = { queryKey: branchesQueryKey, endpoint: '/api/v1/branches' };

/** The field's own message of a 422 (the row has no field to show it beside), else the server's message. */
function refusal(error: unknown): string | undefined {
  if (!(error instanceof ApiError) || error.status === 0) return undefined;
  return Object.values(error.errors)[0]?.[0] ?? error.message;
}

const DONE: Record<Exclude<BranchAction, 'delete'>, string> = {
  'make-default': 'branches.list.madeDefault',
  deactivate: 'branches.list.deactivated',
  activate: 'branches.list.activated',
};

export function BranchesPage() {
  const { t } = useTranslation();
  const can = useCan();
  const [, setAddress] = useSearchParams();
  const action = useBranchAction();
  // The dialog form: `{}` for a new branch, the row for an edit.
  const [editing, setEditing] = useState<{ branch?: Branch } | null>(null);
  // The question stays while its dialog closes, so the closing dialog keeps its words and the focus its row.
  const [asking, setAsking] = useState<{ branch: Branch; open: boolean } | null>(null);

  const manage = can('branches.manage');
  // A choice made while an action runs is ignored, so each has its own answer; the menus stay in place.
  const run = (branch: Branch, name: Exclude<BranchAction, 'delete'>) =>
    !action.isPending &&
    action.mutate(
      { branch, action: name },
      {
        onSuccess: () => toast.show({ message: t(DONE[name], { name: branch.name }) }),
        onError: (error) => {
          if (error instanceof ApiError && error.status === 422) toast.show({ message: refusal(error) ?? '', tone: 'warning' });
        },
      },
    );
  const edit = (branch: Branch) => setEditing({ branch });
  const columns = branchColumns(
    manage
      ? {
          edit,
          makeDefault: (branch) => run(branch, 'make-default'),
          off: (branch) => run(branch, 'deactivate'),
          on: (branch) => run(branch, 'activate'),
          remove: (branch) => !action.isPending && setAsking({ branch, open: true }),
        }
      : null,
  );

  const fields: FilterField[] = [
    { kind: 'search', label: 'branches.list.search' },
    {
      kind: 'select',
      name: 'is_active',
      label: 'branches.list.status',
      options: [
        { value: '1', label: 'status.record.active' },
        { value: '0', label: 'status.record.inactive' },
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

  // A refused row action other than a field's (`plan_limit_reached`, offline) at the top; the delete dialog says its own.
  const failure = action.error && !asking?.open && !(action.error instanceof ApiError && action.error.status === 422) ? action.error : null;

  return (
    <ListPage
      header={<PageHeader title={t('branches.list.title')} mainAction={manage ? { label: t('branches.list.new'), icon: RiAddLine, onClick: () => setEditing({}) } : undefined} />}
      message={failure && <FailureAlert error={failure} />}
      toolbar={<FilterBar fields={fields} />}
      table={
        <>
          <DataTable<Branch>
            caption='branches.list.caption'
            columns={columns}
            source={SOURCE}
            defaultSort='code'
            urlFilters
            onRowOpen={manage ? edit : undefined}
            empty={{
              text: 'branches.list.empty',
              action: (
                <Button.Root variant='neutral' mode='stroke' size='small' onClick={clear}>
                  {t('filters.clear')}
                </Button.Root>
              ),
            }}
          />
          {editing && <BranchDialog branch={editing.branch} onClose={() => setEditing(null)} />}
          <ConfirmDialog
            open={asking?.open === true}
            onOpenChange={(open) => {
              if (open) return;
              setAsking((question) => question && { ...question, open: false });
              action.reset();
            }}
            title={t('branches.list.deleteTitle', { name: asking?.branch.name ?? '' })}
            body={t('branches.list.deleteBody')}
            confirmLabel={t('branches.list.delete')}
            tone='error'
            onConfirm={async () => {
              const { branch } = asking!;
              await action.mutateAsync({ branch, action: 'delete' });
              toast.show({ message: t('branches.list.deleted', { name: branch.name }) });
            }}
            error={refusal(action.error)}
            returnFocus={() => rowOrFirst(t('branches.list.caption'), asking?.branch.id)}
          />
        </>
      }
    />
  );
}
