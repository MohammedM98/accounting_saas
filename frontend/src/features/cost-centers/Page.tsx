import { RiAddLine } from '@remixicon/react';
import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { isFilterParam } from '@/components/shared/data-table/columns';
import { DataTable } from '@/components/shared/data-table/data-table';
import { FilterBar, type FilterField } from '@/components/shared/filter-bar';
import { TreePage } from '@/components/shared/layout/tree-page';
import { PageHeader } from '@/components/shared/page-header';
import { toast } from '@/components/shared/toast';
import * as Button from '@/components/ui/button';
import { ApiError } from '@/lib/api';
import { useCan } from '@/lib/permissions';
import { costCentersQueryKey, useCostCenterAction, type CostCenter } from './api';
import { costCenterColumns } from './columns';
import { CostCenterDialog } from './CostCenterDialog';

// S2-08 Cost centers (docs/screens/S2.md) on TreePage as S2-01: PageHeader ("مركز تكلفة جديد"),
// FilterBar (search, status opening on "نشط") and DataTable in tree mode: the top level first, a
// group's children when it opens, the flat list of matches with their paths on a search. A row, or
// "تعديل", opens the dialog form in place; "إضافة مركز فرعي" opens it under the group. Switching off
// and deleting ask first and say a refusal (`has_history`) in the dialog; "تفعيل" says one in a toast.
// With no center at all, the empty state says what centers are for. A read-only company keeps the
// tree and loses the main action and the row menus (V-33).

const SOURCE = { queryKey: costCentersQueryKey, endpoint: '/api/v1/cost-centers' };
const STATUS = 'filter[is_active]';

/** The field's own message of a 422 (the row has no field to show it beside), else the server's message. */
function refusal(error: unknown): string | undefined {
  if (!(error instanceof ApiError) || error.status === 0) return undefined;
  // A failure that is not the API's JSON (a 502 page) has no message: the screen's own words then.
  return Object.values(error.errors)[0]?.[0] || error.message || undefined;
}

export function CostCentersPage() {
  const { t } = useTranslation();
  const can = useCan();
  const [address, setAddress] = useSearchParams();
  const action = useCostCenterAction();
  // The dialog form: `{}` for a new center, `{ parent }` under a group, `{ center }` for an edit.
  const [editing, setEditing] = useState<{ center?: CostCenter; parent?: CostCenter } | null>(null);
  const [asking, setAsking] = useState<{ center: CostCenter; action: 'deactivate' | 'delete' } | null>(null);
  const [total, setTotal] = useState<number | null>(null);
  // A row deleted or switched off leaves the list with its menu: the focus then goes to the tree's first row.
  const gone = useRef(false);

  // The status opens on "نشط" (part 6) when the address names none; the table waits for it, so its
  // first call carries it. "الكل" stays in the address as an empty value, so a return keeps it.
  const hasStatus = address.has(STATUS);
  useEffect(() => {
    if (hasStatus) return;
    setAddress(
      (current) => {
        const next = new URLSearchParams(current);
        next.set(STATUS, '1');
        return next;
      },
      { replace: true },
    );
  }, [hasStatus, setAddress]);

  const manage = can('cost-centers.manage');
  const searching = Boolean(address.get('search'));
  // Only a search or the switched-off centers can hide every center; with none, there is no center
  // yet (or, on "نشط", none active), and the empty state says what centers are for.
  const filtered = searching || address.get(STATUS) === '0';
  const edit = (center: CostCenter) => setEditing({ center });
  const ask = (center: CostCenter, name: 'deactivate' | 'delete') => !action.isPending && setAsking({ center, action: name });
  const columns = costCenterColumns(
    manage
      ? {
          addChild: (parent) => setEditing({ parent }),
          edit,
          off: (center) => ask(center, 'deactivate'),
          on: (center) =>
            !action.isPending &&
            action.mutate(
              { center, action: 'activate' },
              {
                onSuccess: () => toast.show({ message: t('costCenters.list.activated', { name: center.name }) }),
                onError: (error) => toast.show({ message: refusal(error) ?? t('costCenters.list.failed'), tone: 'warning' }),
              },
            ),
          remove: (center) => ask(center, 'delete'),
        }
      : null,
    searching,
  );

  const fields: FilterField[] = [
    { kind: 'search', label: 'costCenters.list.search' },
    {
      kind: 'select',
      name: 'is_active',
      label: 'costCenters.list.status',
      keepAll: true,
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

  const deleting = asking?.action === 'delete';
  return (
    <TreePage
      header={<PageHeader title={t('costCenters.list.title')} mainAction={manage ? { label: t('costCenters.list.new'), icon: RiAddLine, onClick: () => setEditing({}) } : undefined} />}
      toolbar={<FilterBar fields={fields} />}
      tree={
        hasStatus && (
          <>
            <DataTable<CostCenter>
              caption='costCenters.list.caption'
              columns={columns}
              source={SOURCE}
              defaultSort='code'
              urlFilters
              tree={{ param: 'filter[parent_id]', isGroup: (center) => center.is_group, onTotal: setTotal }}
              onRowOpen={manage ? edit : undefined}
              empty={
                filtered
                  ? {
                      text: 'costCenters.list.noMatch',
                      action: (
                        <Button.Root variant='neutral' mode='stroke' size='small' onClick={clear}>
                          {t('filters.clear')}
                        </Button.Root>
                      ),
                    }
                  : {
                      text: 'costCenters.list.empty',
                      action: manage && (
                        <Button.Root variant='primary' mode='stroke' size='small' onClick={() => setEditing({})}>
                          {t('costCenters.list.new')}
                        </Button.Root>
                      ),
                    }
              }
            />
            {editing && <CostCenterDialog center={editing.center} parent={editing.parent} onClose={() => setEditing(null)} />}
            <ConfirmDialog
              open={asking !== null}
              onOpenChange={(open) => {
                if (open) return;
                setAsking(null);
                action.reset();
              }}
              title={t(deleting ? 'costCenters.list.deleteTitle' : 'costCenters.list.deactivateTitle', { name: asking?.center.name ?? '' })}
              body={t(deleting ? 'costCenters.list.deleteBody' : 'costCenters.list.deactivateBody')}
              confirmLabel={t(deleting ? 'costCenters.list.delete' : 'costCenters.list.deactivate')}
              tone={deleting ? 'error' : 'neutral'}
              onConfirm={async () => {
                const { center, action: name } = asking!;
                await action.mutateAsync({ center, action: name });
                // A switched-off row stays when every status shows; it keeps the focus then.
                gone.current = name === 'delete' || address.get(STATUS) === '1';
                toast.show({ message: t(name === 'delete' ? 'costCenters.list.deleted' : 'costCenters.list.deactivated', { name: center.name }) });
              }}
              error={refusal(action.error)}
              returnFocus={() => {
                const row = gone.current ? document.querySelector<HTMLElement>('tbody tr[tabindex]') : null;
                gone.current = false;
                return row;
              }}
            />
          </>
        )
      }
      // No count under the empty state, which already says there is none.
      count={total && !searching ? t('costCenters.list.count', { count: total }) : undefined}
    />
  );
}
