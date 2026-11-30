import { RiAddLine, RiArrowDownSLine, RiArrowRightLine, RiArrowRightSLine, RiDownloadLine, RiMore2Fill, RiSearchLine } from '@remixicon/react';
import { useTranslation } from 'react-i18next';
import { TreePage } from '@/components/shared/layout/tree-page';
import { StateBlock } from '@/components/shared/state-block';
import * as Alert from '@/components/ui/alert';
import * as Button from '@/components/ui/button';
import * as CompactButton from '@/components/ui/compact-button';
import * as Input from '@/components/ui/input';
import * as LinkButton from '@/components/ui/link-button';
import { accountTree, type AccountNode } from '@/test/mocks/foundations';
import { DevFrame, DevHeader, useDevState } from './frame';
import { PlaceholderTable, StatusWord, type PlaceholderColumn } from './parts';

// `/dev/foundations/tree` (PK-00-P4-10): TreePage filled with the chart of accounts (S2-01). The
// rows are indented by their level; a group has its chevron, pointing to the start when closed and
// down when open. `DataTable`'s tree mode (PK-05) replaces the placeholder table.

const STATES = ['data', 'loading', 'empty', 'error', 'readOnly'] as const;

// The indent of each level, as the tree mode will draw it.
const INDENT = ['', 'ps-0', 'ps-6', 'ps-12'] as const;

export function TreeFoundation() {
  const { t } = useTranslation();
  const [state, picker] = useDevState(STATES);
  const r = (key: string, options?: Record<string, unknown>) => t(`dev.foundations.tree.${key}`, options ?? {});
  const readOnly = state === 'readOnly';

  const columns: PlaceholderColumn<AccountNode>[] = [
    {
      key: 'account',
      header: r('account'),
      type: 'status',
      width: '42%',
      value: (row) => (
        <span className={`flex items-center gap-2 ${INDENT[row.level] ?? ''}`}>
          {row.is_group ? (
            <CompactButton.Root type='button' variant='ghost' size='medium' aria-expanded={Boolean(row.open)} aria-label={r(row.open ? 'close' : 'open', { name: row.name })}>
              <CompactButton.Icon as={row.open ? RiArrowDownSLine : RiArrowRightSLine} className={row.open ? undefined : 'mirror-rtl'} />
            </CompactButton.Root>
          ) : (
            <span aria-hidden className='inline-block size-5' />
          )}
          <span className='num text-text-sub-600'>{row.code}</span>
          <bdi className={row.is_group ? 'text-label-sm text-text-strong-950' : 'text-text-strong-950'}>{row.name}</bdi>
        </span>
      ),
    },
    { key: 'type', header: r('type'), type: 'text', value: (row) => r(`types.${row.type}`) },
    { key: 'balance', header: r('balance'), type: 'money', value: (row) => row.balance },
    { key: 'status', header: r('status'), type: 'status', value: (row) => <StatusWord status={row.is_active ? 'active' : 'inactive'} label={r(row.is_active ? 'active' : 'inactive')} /> },
  ];

  const tree =
    state === 'loading' ? (
      <StateBlock state='loading' shape='tree' />
    ) : state === 'error' ? (
      <StateBlock state='error' message={r('error')} onRetry={() => {}} />
    ) : state === 'empty' ? (
      <StateBlock
        state='empty'
        text={r('empty')}
        action={
          <Button.Root variant='primary' mode='filled' size='small'>
            {r('useTemplate')}
          </Button.Root>
        }
      />
    ) : (
      <PlaceholderTable
        caption={r('title')}
        columns={columns}
        rows={accountTree}
        rowEndHeader={r('actions')}
        rowEnd={
          readOnly
            ? undefined
            : (row) => (
          <CompactButton.Root type='button' variant='ghost' size='large' aria-label={r('rowMenu', { name: row.name })}>
            <CompactButton.Icon as={RiMore2Fill} />
          </CompactButton.Root>
        )
        }
      />
    );

  return (
    <DevFrame>
      {picker}
      <TreePage
        header={
          <div className='flex flex-col gap-3'>
            <DevHeader
              title={r('title')}
              line={r('line')}
              actions={
                <>
                  <Button.Root variant='neutral' mode='stroke' size='xsmall'>
                    <Button.Icon as={RiDownloadLine} />
                    {r('export')}
                  </Button.Root>
                  {!readOnly && (
                    <Button.Root variant='primary' mode='filled' size='xsmall'>
                      <Button.Icon as={RiAddLine} />
                      {r('new')}
                    </Button.Root>
                  )}
                </>
              }
            />
            {readOnly && (
              <Alert.Root variant='lighter' status='information' size='small'>
                {r('readOnly')}
              </Alert.Root>
            )}
          </div>
        }
        toolbar={
          <Input.Root size='xsmall' className='w-full sm:w-64'>
            <Input.Wrapper>
              <Input.Icon as={RiSearchLine} />
              <Input.Input type='search' placeholder={r('search')} aria-label={r('searchLabel')} />
            </Input.Wrapper>
          </Input.Root>
        }
        tree={tree}
        count={state === 'data' || readOnly ? r('count', { count: 5 }) : undefined}
        footer={
          <LinkButton.Root variant='primary' size='medium'>
            {r('next')}
            <LinkButton.Icon as={RiArrowRightLine} className='mirror-rtl' />
          </LinkButton.Root>
        }
      />
    </DevFrame>
  );
}
