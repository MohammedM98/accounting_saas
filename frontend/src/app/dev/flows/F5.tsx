import { RiInformationLine } from '@remixicon/react';
import { useTranslation } from 'react-i18next';
import { DocumentFormPage } from '@/components/shared/layout/document-form-page';
import { InfoGrid } from '@/components/shared/layout/document-view-page';
import * as Alert from '@/components/ui/alert';
import * as Button from '@/components/ui/button';
import { formatDate } from '@/lib/date';
import { approvedReturn, paidInvoice, salesReturn, type ReturnLine } from '@/test/mocks/flows';
import { DevHeader } from '../foundations/frame';
import { Amount, PlaceholderTable, PlaceholderTotals, StatusWord, TextField, type PlaceholderColumn } from '../foundations/parts';
import { code, date, InvoiceView } from './documents';
import { ltr, NextButton, type FlowStep, type StepProps } from './flow';

// F5 Return (plan B11): open the invoice (S3-09), the return form opened from it (S3-11), approve;
// then the return's own view (S3-09).

function useF5() {
  const { t } = useTranslation();
  return (key: string, options?: Record<string, unknown>) => t(`dev.flows.f5.${key}`, options ?? {});
}

function Invoice({ to }: StepProps) {
  const a = useF5();
  return <InvoiceView title={a('invoiceTitle')} partnerLabel={a('customer')} invoice={paidInvoice} status='paid' actions={<NextButton to={to('return-form')}>{a('createReturn')}</NextButton>} />;
}

function ReturnForm({ to }: StepProps) {
  const a = useF5();
  const r = salesReturn;
  const columns: PlaceholderColumn<ReturnLine>[] = [
    { key: 'no', header: '#', type: 'code', value: (row) => String(row.id) },
    { key: 'description', header: a('description'), type: 'text', width: '24%', value: (row) => row.description },
    { key: 'sold', header: a('sold'), type: 'code', value: (row) => row.sold },
    { key: 'before', header: a('returnedBefore'), type: 'code', value: (row) => row.returned_before },
    { key: 'returnable', header: a('returnable'), type: 'code', value: (row) => row.returnable },
    { key: 'toReturn', header: a('toReturn'), type: 'code', value: (row) => row.to_return },
    { key: 'price', header: a('unitPrice'), type: 'money', value: (row) => row.unit_price },
    { key: 'total', header: a('lineTotal'), type: 'money', value: (row) => row.total },
  ];
  return (
    <DocumentFormPage
      header={
        <>
          <DevHeader title={a('returnTitle')} />
          <StatusWord status='draft' label={a('draft')} />
        </>
      }
      main={<NextButton to={to('return')}>{a('approve')}</NextButton>}
      actions={
        <Button.Root type='submit' variant='neutral' mode='stroke' size='small'>
          {a('saveDraft')}
        </Button.Root>
      }
      // The original invoice, read-only: the return keeps its party, currency and tax (V-25).
      message={
        <div className='rounded-xl bg-bg-weak-50 p-4 ring-1 ring-stroke-soft-200 ring-inset'>
          <InfoGrid
            items={[
              { key: 'invoice', label: a('original'), value: code(paidInvoice.number ?? '') },
              { key: 'date', label: a('invoiceDate'), value: date(paidInvoice.invoice_date) },
              { key: 'partner', label: a('customer'), value: <bdi>{paidInvoice.partner}</bdi> },
              { key: 'total', label: a('invoiceTotal'), value: <Amount value={paidInvoice.total} /> },
            ]}
          />
        </div>
      }
      onSubmit={(event) => event.preventDefault()}
      fields={
        <>
          <TextField id='flow-return-date' label={a('returnDate')} ltr defaultValue={formatDate(r.invoice_date)} />
          <TextField id='flow-return-notes' label={a('notes')} defaultValue={r.notes} className='col-span-full' />
        </>
      }
      lines={<PlaceholderTable caption={a('lines')} columns={columns} rows={r.items} />}
      totals={
        <PlaceholderTotals
          label={a('totals')}
          rows={[
            [a('subtotal'), r.subtotal],
            [a('taxTotal'), r.tax_total],
            [a('total'), r.total],
          ]}
          unbalanced=''
        />
      }
    />
  );
}

function Return() {
  const a = useF5();
  return (
    <InvoiceView
      title={a('returnTitle')}
      partnerLabel={a('customer')}
      invoice={approvedReturn}
      status='approved'
      actions={null}
      banners={
        <Alert.Root variant='lighter' status='information' size='small'>
          <Alert.Icon as={RiInformationLine} />
          {a('fromInvoice', { number: ltr(paidInvoice.number) })}
        </Alert.Root>
      }
    />
  );
}

export const f5: FlowStep[] = [
  { slug: 'invoice', code: 'S3-09', Page: Invoice },
  { slug: 'return-form', code: 'S3-11', Page: ReturnForm },
  { slug: 'return', code: 'S3-09', Page: Return },
];
