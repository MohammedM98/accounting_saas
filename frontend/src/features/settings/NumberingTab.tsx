import { RiArrowLeftSLine } from '@remixicon/react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { DataTable, type Column, type DataSource } from '@/components/shared/data-table/data-table';
import { FormSection } from '@/components/shared/layout/form-page';
import * as LinkButton from '@/components/ui/link-button';
import { useCan } from '@/lib/permissions';
import type { DocumentSequence } from './api';
import type { TabParts } from './CompanyTab';

// The numbering tab of S1-12 (part 1, item 5): a read-only table, one row per document type, in the
// database file's order, as the server answers it (screens S1, point 14: no write route). Until
// PK-04-P4-04 lists the fiscal years there is no year select: the server answers the year that
// contains today (decisions 71 and 76). Before the first fiscal year the list is empty, and says so
// with the link to S2-04 (part 4). No "حفظ". The example and the next number come right after the type,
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
  return children({
    body: (
      <FormSection title={t('settings.numbering.caption')} line={t('settings.numbering.line')}>
        <DataTable<DocumentSequence>
          caption='settings.numbering.caption'
          columns={COLUMNS}
          source={SOURCE}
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
      </FormSection>
    ),
  });
}
