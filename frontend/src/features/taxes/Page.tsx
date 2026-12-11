import { RiAddLine } from '@remixicon/react';
import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { isFilterParam } from '@/components/shared/data-table/columns';
import { DataTable } from '@/components/shared/data-table/data-table';
import { FilterBar, type FilterField } from '@/components/shared/filter-bar';
import { ListPage } from '@/components/shared/layout/list-page';
import { PageHeader } from '@/components/shared/page-header';
import { toast } from '@/components/shared/toast';
import * as Button from '@/components/ui/button';
import { ApiError } from '@/lib/api';
import { useCan } from '@/lib/permissions';
import { taxesQueryKey, useTaxAction, type Tax } from './api';
import { taxColumns } from './columns';
import { TaxDialog } from './TaxDialog';

// S3-03 Taxes (docs/screens/S3.md) on the list pattern of S1-11: ListPage with PageHeader ("ضريبة
// جديدة"), FilterBar (search, status opening on "نشط", part 6) and DataTable (server sort by code,
// pages, the row menu); a row, or "تعديل", opens the dialog form in place. No statistics strip and no
// bulk bar (part 1). "تعطيل" and "تفعيل" run at once and say a refusal (a tax made a default since the
// list was read, offline) in a toast; "حذف" asks first and says its refusal (`has_history`) in its dialog. A read-only company keeps the list and loses the button
// and the row menu (V-33). The screen calculates nothing: the rate, `in_use` and the defaults are the API's.

const SOURCE = { queryKey: taxesQueryKey, endpoint: '/api/v1/taxes' };
const STATUS = 'filter[is_active]';

/** The field's own message of a 422 (the row has no field to show it beside), else the server's message. */
function refusal(error: unknown): string | undefined {
  if (!(error instanceof ApiError) || error.status === 0) return undefined;
  return Object.values(error.errors)[0]?.[0] || error.message || undefined;
}

export function TaxesPage() {
  const { t } = useTranslation();
  const can = useCan();
  const [address, setAddress] = useSearchParams();
  const action = useTaxAction();
  // The dialog form: `{}` for a new tax, the row for an edit.
  const [editing, setEditing] = useState<{ tax?: Tax } | null>(null);
  const [asking, setAsking] = useState<Tax | null>(null);
  // After a delete the row and the menu that opened the dialog are gone: the first row takes the focus.
  const gone = useRef(false);

  const manage = can('taxes.manage');

  // The status opens on "نشط" (part 6) when the address names none; the table waits for it, so its first
  // call carries it. "الكل" stays in the address as an empty value, so a return keeps it.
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

  const run = (tax: Tax, name: 'deactivate' | 'activate') =>
    !action.isPending &&
    action.mutate(
      { tax, action: name },
      {
        onSuccess: () => toast.show({ message: t(`taxes.list.${name}d`, { name: tax.name }) }),
        onError: (error) => toast.show({ message: refusal(error) ?? t('taxes.list.failed'), tone: 'warning' }),
      },
    );
  const edit = (tax: Tax) => setEditing({ tax });
  const columns = taxColumns(
    manage
      ? {
          edit,
          off: (tax) => run(tax, 'deactivate'),
          on: (tax) => run(tax, 'activate'),
          remove: (tax) => !action.isPending && setAsking(tax),
        }
      : null,
    // The defaults are set in S1-12 (part 3): the badges open it for whoever may change them.
    can('settings.manage') ? '/settings/defaults' : undefined,
  );

  const fields: FilterField[] = [
    { kind: 'search', label: 'taxes.list.search' },
    {
      kind: 'select',
      name: 'is_active',
      label: 'taxes.list.status',
      keepAll: true,
      options: [
        { value: '1', label: 'status.record.active' },
        { value: '0', label: 'status.record.inactive' },
      ],
    },
  ];

  // A filter beyond the default "نشط": only then is the empty list a search with no match.
  const narrowed = [...address].some(([name, value]) => isFilterParam(name) && value !== '' && !(name === STATUS && value === '1'));
  const clear = () =>
    setAddress(
      (current) => {
        const next = new URLSearchParams(current);
        for (const name of [...next.keys()]) if (isFilterParam(name)) next.delete(name);
        // Back to the default "نشط" in one step, so the table stays in place.
        next.set(STATUS, '1');
        return next;
      },
      { replace: true },
    );
  const newTax = () => setEditing({});

  return (
    <ListPage
      header={<PageHeader title={t('taxes.list.title')} mainAction={manage ? { label: t('taxes.list.new'), icon: RiAddLine, onClick: newTax } : undefined} />}
      toolbar={<FilterBar fields={fields} />}
      table={
        hasStatus && (
          <>
            <DataTable<Tax>
              caption='taxes.list.caption'
              columns={columns}
              source={SOURCE}
              defaultSort='code'
              urlFilters
              onRowOpen={manage ? edit : undefined}
              empty={{
                text: narrowed ? 'taxes.list.noMatch' : 'taxes.list.empty',
                action: narrowed ? (
                  <Button.Root variant='neutral' mode='stroke' size='small' onClick={clear}>
                    {t('filters.clear')}
                  </Button.Root>
                ) : (
                  manage && (
                    <Button.Root variant='primary' mode='filled' size='small' onClick={newTax}>
                      <Button.Icon as={RiAddLine} />
                      {t('taxes.list.new')}
                    </Button.Root>
                  )
                ),
              }}
            />
            {editing && <TaxDialog tax={editing.tax} onClose={() => setEditing(null)} />}
            <ConfirmDialog
              open={asking !== null}
              onOpenChange={(open) => {
                if (open) return;
                setAsking(null);
                action.reset();
              }}
              title={t('taxes.list.deleteTitle', { name: asking?.name ?? '' })}
              body={t('taxes.list.deleteBody')}
              confirmLabel={t('taxes.list.delete')}
              tone='error'
              onConfirm={async () => {
                const tax = asking!;
                await action.mutateAsync({ tax, action: 'delete' });
                gone.current = true;
                toast.show({ message: t('taxes.list.deleted', { name: tax.name }) });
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
    />
  );
}
