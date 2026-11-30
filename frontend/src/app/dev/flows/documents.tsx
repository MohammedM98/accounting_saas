import { RiFilePdf2Line } from '@remixicon/react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { DocumentFormPage } from '@/components/shared/layout/document-form-page';
import { DocumentViewPage, InfoGrid, type InfoItem } from '@/components/shared/layout/document-view-page';
import * as Button from '@/components/ui/button';
import { formatDate, formatMoment } from '@/lib/date';
import type { Money } from '@/lib/money';
import type { Allocation, ItemLine } from '@/test/mocks/flows';
import { filterLists } from '@/test/mocks/foundations';
import { DevHeader } from '../foundations/frame';
import { Amount, ChoiceField, PlaceholderTable, PlaceholderTotals, StatusWord, TextField, type PlaceholderColumn } from '../foundations/parts';

// The document pages the trade flows share (F3, F4, F5): the invoice form and view, the voucher form
// and view. Each is DocumentFormPage or DocumentViewPage filled with a placeholder answer; the main
// action is a link to the next step. Lines are drawn read-only until `LinesEditor` exists.

type Invoice = {
  number: string | null;
  invoice_date: string;
  due_date: string | null;
  partner: string;
  branch: string;
  currency: string;
  items: ItemLine[];
  subtotal: Money;
  tax_total: Money;
  total: Money;
  paid: Money;
  remaining: Money;
};

export const date = (value: string) => <span className='num'>{formatDate(value)}</span>;
export const code = (value: string) => (
  <span dir='ltr' className='num'>
    {value}
  </span>
);

function useText() {
  const { t } = useTranslation();
  return (key: string, options?: Record<string, unknown>) => t(`dev.flows.doc.${key}`, options ?? {});
}

function useItemColumns(): PlaceholderColumn<ItemLine>[] {
  const d = useText();
  return [
    { key: 'no', header: '#', type: 'code', value: (row) => String(row.id) },
    { key: 'description', header: d('description'), type: 'text', width: '24%', value: (row) => row.description },
    { key: 'account', header: d('account'), type: 'text', value: (row) => row.account },
    { key: 'quantity', header: d('quantity'), type: 'code', value: (row) => row.quantity },
    { key: 'price', header: d('unitPrice'), type: 'money', value: (row) => row.unit_price },
    { key: 'tax', header: d('tax'), type: 'code', value: (row) => row.tax },
    { key: 'taxAmount', header: d('taxAmount'), type: 'money', value: (row) => row.tax_amount },
    { key: 'total', header: d('lineTotal'), type: 'money', value: (row) => row.total },
  ];
}

function InvoiceTotals({ invoice, paid }: { invoice: Invoice; paid?: boolean }) {
  const d = useText();
  return (
    <PlaceholderTotals
      label={d('totals')}
      rows={[
        [d('subtotal'), invoice.subtotal],
        [d('taxTotal'), invoice.tax_total],
        [d('total'), invoice.total],
        ...(paid
          ? ([
              [d('paid'), invoice.paid],
              [d('remaining'), invoice.remaining],
            ] as [string, Money][])
          : []),
      ]}
      unbalanced=''
    />
  );
}

const prevent = (event: { preventDefault: () => void }) => event.preventDefault();

/** S3-06 and S3-08: a draft invoice with "اعتماد" as its main action. */
export function InvoiceForm({ title, partnerLabel, invoice, main }: { title: string; partnerLabel: string; invoice: Invoice; main: ReactNode }) {
  const d = useText();
  return (
    <DocumentFormPage
      header={
        <>
          <DevHeader title={title} />
          <StatusWord status='draft' label={d('status.draft')} />
        </>
      }
      main={main}
      actions={
        <Button.Root type='submit' variant='neutral' mode='stroke' size='small'>
          {d('saveDraft')}
        </Button.Root>
      }
      onSubmit={prevent}
      fields={
        <>
          <TextField id='flow-invoice-partner' label={partnerLabel} defaultValue={invoice.partner} />
          <TextField id='flow-invoice-date' label={d('invoiceDate')} ltr defaultValue={formatDate(invoice.invoice_date)} />
          <TextField id='flow-invoice-due' label={d('dueDate')} ltr defaultValue={invoice.due_date ? formatDate(invoice.due_date) : ''} />
          <ChoiceField id='flow-invoice-branch' label={d('branch')} defaultValue='1' options={filterLists.branches.map((b): [string, string] => [String(b.id), b.name])} />
        </>
      }
      lines={<PlaceholderTable caption={d('lines')} columns={useItemColumns()} rows={invoice.items} />}
      totals={<InvoiceTotals invoice={invoice} />}
    />
  );
}

/** S3-09: an approved, paid or returned invoice, with the actions its state allows. */
export function InvoiceView({
  title,
  partnerLabel,
  invoice,
  status,
  actions,
  banners,
}: {
  title: string;
  partnerLabel: string;
  invoice: Invoice;
  status: 'approved' | 'paid';
  actions: ReactNode;
  banners?: ReactNode;
}) {
  const d = useText();
  const items: InfoItem[] = [
    { key: 'partner', label: partnerLabel, value: <bdi>{invoice.partner}</bdi> },
    { key: 'date', label: d('invoiceDate'), value: date(invoice.invoice_date) },
    { key: 'due', label: d('dueDate'), value: invoice.due_date && date(invoice.due_date) },
    { key: 'branch', label: d('branch'), value: invoice.branch },
    { key: 'currency', label: d('currency'), value: code(invoice.currency) },
  ];
  return (
    <DocumentViewPage
      header={
        <>
          <DevHeader title={`${title} ${invoice.number ?? ''}`.trim()} />
          <StatusWord status={status} label={d(`status.${status}`)} />
        </>
      }
      actions={
        <>
          <Button.Root type='button' variant='neutral' mode='stroke' size='small'>
            <Button.Icon as={RiFilePdf2Line} />
            {d('pdf')}
          </Button.Root>
          {actions}
        </>
      }
      // F3's "print" step: the view prints itself; the A4 layout is `PrintLayout` (PK-00-P4-19).
      onPrint={() => window.print()}
      banners={banners}
      info={<InfoGrid items={items} />}
      lines={<PlaceholderTable caption={d('lines')} columns={useItemColumns()} rows={invoice.items} />}
      totals={<InvoiceTotals invoice={invoice} paid />}
    />
  );
}

function useAllocationColumns(): PlaceholderColumn<Allocation>[] {
  const d = useText();
  return [
    { key: 'invoice', header: d('invoice'), type: 'code', value: (row) => row.invoice },
    { key: 'date', header: d('invoiceDate'), type: 'date', value: (row) => row.invoice_date },
    { key: 'remaining', header: d('openBalance'), type: 'money', value: (row) => row.remaining },
    { key: 'allocated', header: d('allocated'), type: 'money', value: (row) => row.allocated },
  ];
}

type Voucher = { number: string; voucher_date: string; partner: string; cash_account: string; allocations: Allocation[]; total: Money };

/** S3-13 and S3-14: a voucher against the invoice, with "ترحيل" as its main action. */
export function VoucherForm({ title, partnerLabel, voucher, method, extra, main }: { title: string; partnerLabel: string; voucher: Voucher; method: 'cash' | 'cheque'; extra?: ReactNode; main: ReactNode }) {
  const d = useText();
  return (
    <DocumentFormPage
      header={
        <>
          <DevHeader title={title} />
          <StatusWord status='draft' label={d('status.draft')} />
        </>
      }
      main={main}
      actions={
        <Button.Root type='submit' variant='neutral' mode='stroke' size='small'>
          {d('saveDraft')}
        </Button.Root>
      }
      onSubmit={prevent}
      fields={
        <>
          <TextField id='flow-voucher-partner' label={partnerLabel} defaultValue={voucher.partner} />
          <TextField id='flow-voucher-date' label={d('voucherDate')} ltr defaultValue={formatDate(voucher.voucher_date)} />
          <ChoiceField id='flow-voucher-method' label={d('method')} defaultValue={method} options={[[method, d(`methods.${method}`)]]} />
          <TextField id='flow-voucher-cash' label={d('cashAccount')} defaultValue={voucher.cash_account} />
        </>
      }
      lines={
        <div className='flex min-w-0 flex-col gap-4'>
          <PlaceholderTable caption={d('allocations')} columns={useAllocationColumns()} rows={voucher.allocations} />
          {extra}
        </div>
      }
      totals={<PlaceholderTotals label={d('totals')} rows={[[d('voucherTotal'), voucher.total]]} unbalanced='' />}
    />
  );
}

/** S3-15: the posted voucher, with its related sections (the cheques of a receipt). */
export function VoucherView({ title, partnerLabel, voucher, method, posted, related }: { title: string; partnerLabel: string; voucher: Voucher; method: 'cash' | 'cheque'; posted: { by: string; at: string }; related?: ReactNode }) {
  const d = useText();
  return (
    <DocumentViewPage
      header={
        <>
          <DevHeader title={`${title} ${voucher.number}`} />
          <StatusWord status='posted' label={d('status.posted')} />
        </>
      }
      actions={
        <Button.Root type='button' variant='neutral' mode='stroke' size='small'>
          <Button.Icon as={RiFilePdf2Line} />
          {d('pdf')}
        </Button.Root>
      }
      onPrint={() => window.print()}
      info={
        <InfoGrid
          items={[
            { key: 'partner', label: partnerLabel, value: <bdi>{voucher.partner}</bdi> },
            { key: 'date', label: d('voucherDate'), value: date(voucher.voucher_date) },
            { key: 'method', label: d('method'), value: d(`methods.${method}`) },
            { key: 'cash', label: d('cashAccount'), value: voucher.cash_account },
            { key: 'total', label: d('voucherTotal'), value: <Amount value={voucher.total} /> },
            {
              key: 'posted',
              label: d('postedBy'),
              value: (
                <>
                  <bdi>{posted.by}</bdi> ·{' '}
                  <span dir='ltr' className='num'>
                    {formatMoment(posted.at)}
                  </span>
                </>
              ),
            },
          ]}
        />
      }
      lines={<PlaceholderTable caption={d('allocations')} columns={useAllocationColumns()} rows={voucher.allocations} />}
      related={related}
    />
  );
}

