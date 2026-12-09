import { RiArrowLeftSLine } from '@remixicon/react';
import { useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { useShellDefaults } from '@/app/layout/AppShell';
import { DataTable, type Column, type DataSource } from '@/components/shared/data-table/data-table';
import { FormSection } from '@/components/shared/layout/form-page';
import { StateBlock } from '@/components/shared/state-block';
import * as LinkButton from '@/components/ui/link-button';
import * as Select from '@/components/ui/select';
import { useCan } from '@/lib/permissions';
import { useFiscalYears } from '@/features/fiscal-years/api';
import type { DocumentSequence } from './api';
import type { TabParts } from './CompanyTab';

// The numbering tab of S1-12 (part 1, item 5): a read-only table, one row per document type, in the
// database file's order, as the server answers it (screens S1, point 14: no write route), for the year
// of its select: the fiscal years, opening on the shell's year (decision 76), sent as `filter[series]`.
// Before the first fiscal year there is no select, the server answers the year that contains today
// (decision 71), and the empty list says so with the link to S2-04 (part 4). No "حفظ". The example and the next number come right after the type,
// so a phone's card, which shows three columns, holds them.

const SOURCE: DataSource = { queryKey: ['document-sequences'], endpoint: '/api/v1/document-sequences' };

const COLUMNS: Column<DocumentSequence>[] = [
  { key: 'document_type', header: 'settings.numbering.type', type: 'text', named: 'settings.numbering.types', width: 'md' },
  { key: 'example', header: 'settings.numbering.example', type: 'code', width: 'md' },
  { key: 'next_number', header: 'settings.numbering.next', type: 'code', width: 'sm' },
  { key: 'prefix', header: 'settings.numbering.prefix', type: 'code', width: 'sm' },
  { key: 'series', header: 'settings.numbering.series', type: 'code' },
];

export function NumberingTab({ children }: { children: (parts: TabParts) => ReactNode }) {
  const { t } = useTranslation();
  const can = useCan();
  const shell = useShellDefaults();
  const list = useFiscalYears();
  const years = list.data?.data;
  const [picked, setPicked] = useState<number | null>(null);
  // The year chosen here, else the shell's, else the newest.
  const year = years?.find((y) => y.id === (picked ?? shell.yearId)) ?? years?.[0];
  return children({
    body: (
      <FormSection title={t('settings.numbering.caption')} line={t('settings.numbering.line')}>
        {year && (
          <Select.Root size='small' value={String(year.id)} onValueChange={(value) => setPicked(Number(value))}>
            <Select.Trigger aria-label={t('settings.numbering.year')} className='w-auto min-w-40 self-start'>
              <Select.Value />
            </Select.Trigger>
            <Select.Content>
              {years!.map((y) => (
                <Select.Item key={y.id} value={String(y.id)}>
                  <bdi>{y.name}</bdi>
                </Select.Item>
              ))}
            </Select.Content>
          </Select.Root>
        )}
        {list.isPending ? (
          // The years first, so the numbers are read once, for the year shown.
          <StateBlock state='loading' shape='table' />
        ) : (
          <DataTable<DocumentSequence>
            caption='settings.numbering.caption'
            columns={COLUMNS}
            source={year ? { ...SOURCE, params: { 'filter[series]': year.name } } : SOURCE}
            empty={{
              text: 'settings.numbering.empty',
              action: can('periods.manage') && (
                <LinkButton.Root variant='primary' size='medium' asChild>
                  <Link to='/fiscal-years'>
                    {t('settings.numbering.fiscalYears')}
                    <LinkButton.Icon as={RiArrowLeftSLine} aria-hidden />
                  </Link>
                </LinkButton.Root>
              ),
            }}
          />
        )}
      </FormSection>
    ),
  });
}
