import { RiInformationLine } from '@remixicon/react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { DocumentViewPage, InfoGrid } from '@/components/shared/layout/document-view-page';
import * as Alert from '@/components/ui/alert';
import * as Button from '@/components/ui/button';
import * as LinkButton from '@/components/ui/link-button';
import { formatMoney } from '@/lib/money';
import { cheque, receiptVoucher, salesInvoice, type ChequeEvent, type ChequeLine, type ChequeStatus } from '@/test/mocks/flows';
import { DevHeader } from '../foundations/frame';
import { Amount, PlaceholderTable, StatusWord, type PlaceholderColumn } from '../foundations/parts';
import { code, date, InvoiceForm, InvoiceView, VoucherForm, VoucherView } from './documents';
import { ltr, NextButton, StepButton, type FlowStep, type StepProps } from './flow';

// F3 Sale to cash (plan B11): the sales invoice (S3-06), approved and printed (S3-09), the receipt
// voucher against it (S3-13), posted (S3-15); by cheque, the cheque (S3-17) is deposited, then
// collected or bounced. The cheque's actions are dialogs on S3-17; here each opens the next state.

function useF3() {
  const { t } = useTranslation();
  return (key: string, options?: Record<string, unknown>) => t(`dev.flows.f3.${key}`, options ?? {});
}

function InvoiceDraft({ to }: StepProps) {
  const a = useF3();
  return <InvoiceForm title={a('invoiceTitle')} partnerLabel={a('customer')} invoice={{ ...salesInvoice, number: null }} main={<NextButton to={to('invoice')}>{a('approve')}</NextButton>} />;
}

function Invoice({ to }: StepProps) {
  const a = useF3();
  return <InvoiceView title={a('invoiceTitle')} partnerLabel={a('customer')} invoice={salesInvoice} status='approved' actions={<NextButton to={to('receipt')}>{a('receive')}</NextButton>} />;
}

function useChequeColumns(link?: (row: ChequeLine) => string): PlaceholderColumn<ChequeLine>[] {
  const a = useF3();
  return [
    {
      key: 'number',
      header: a('chequeNumber'),
      type: 'code',
      value: (row) =>
        link ? (
          <LinkButton.Root asChild variant='primary' size='medium' underline>
            <Link to={link(row)} aria-label={a('chequeLink', { number: row.cheque_number })}>
              <span className='num'>{row.cheque_number}</span>
            </Link>
          </LinkButton.Root>
        ) : (
          row.cheque_number
        ),
    },
    { key: 'bank', header: a('bank'), type: 'text', value: (row) => row.bank_name },
    { key: 'due', header: a('due'), type: 'date', value: (row) => row.due_date },
    { key: 'amount', header: a('amount'), type: 'money', value: (row) => row.amount },
  ];
}

function Receipt({ to }: StepProps) {
  const a = useF3();
  const columns = useChequeColumns();
  return (
    <VoucherForm
      title={a('receiptTitle')}
      partnerLabel={a('customer')}
      voucher={receiptVoucher}
      method='cheque'
      main={<NextButton to={to('voucher')}>{a('post')}</NextButton>}
      extra={<PlaceholderTable caption={a('cheques')} columns={columns} rows={receiptVoucher.cheques} />}
    />
  );
}

function Voucher({ to }: StepProps) {
  const a = useF3();
  const columns = useChequeColumns(() => to('cheque'));
  return (
    <VoucherView
      title={a('receiptTitle')}
      partnerLabel={a('customer')}
      voucher={receiptVoucher}
      method='cheque'
      posted={receiptVoucher.posted}
      related={
        <section className='flex flex-col gap-3'>
          <h2 className='text-label-md text-text-strong-950'>{a('cheques')}</h2>
          <PlaceholderTable caption={a('cheques')} columns={columns} rows={receiptVoucher.cheques} />
        </section>
      }
    />
  );
}

// The events of the history up to each state.
const REACHED: Record<ChequeStatus, ChequeStatus[]> = {
  in_hand: ['in_hand'],
  deposited: ['in_hand', 'deposited'],
  collected: ['in_hand', 'deposited', 'collected'],
  bounced: ['in_hand', 'deposited', 'bounced'],
};

/** S3-17 in one state: the actions that state allows, and the history up to it. */
function Cheque({ status, to }: StepProps & { status: ChequeStatus }) {
  const a = useF3();
  const history = cheque.history.filter((event) => REACHED[status].includes(event.event));
  const columns: PlaceholderColumn<ChequeEvent>[] = [
    { key: 'event', header: a('event'), type: 'text', value: (row) => a(`events.${row.event}`) },
    { key: 'date', header: a('date'), type: 'date', value: (row) => row.date },
    { key: 'bank', header: a('ourBank'), type: 'text', value: (row) => row.bank },
    { key: 'entry', header: a('entry'), type: 'code', value: (row) => row.entry },
    { key: 'notes', header: a('notes'), type: 'text', value: (row) => row.notes },
  ];
  const actions =
    status === 'in_hand' ? (
      <NextButton to={to('cheque-deposited')}>{a('deposit')}</NextButton>
    ) : status === 'deposited' ? (
      <>
        <StepButton to={to('cheque-bounced')}>{a('bounce')}</StepButton>
        <NextButton to={to('cheque-collected')}>{a('collect')}</NextButton>
      </>
    ) : null;
  return (
    <DocumentViewPage
      header={
        <>
          <DevHeader title={`${a('chequeTitle')} ${cheque.cheque_number}`} />
          <StatusWord status={status} label={a(`status.${status}`)} />
        </>
      }
      actions={
        <>
          <Button.Root asChild variant='neutral' mode='stroke' size='small'>
            <Link to={to('voucher')}>{a('viewVoucher')}</Link>
          </Button.Root>
          {actions}
        </>
      }
      banners={
        status === 'bounced' && (
          <Alert.Root variant='lighter' status='warning' size='small'>
            <Alert.Icon as={RiInformationLine} />
            {a('released', { invoice: ltr(salesInvoice.number), amount: ltr(formatMoney(cheque.amount, 2)) })}
          </Alert.Root>
        )
      }
      info={
        <InfoGrid
          items={[
            { key: 'partner', label: a('customer'), value: <bdi>{cheque.partner}</bdi> },
            { key: 'bank', label: a('bank'), value: cheque.bank_name },
            { key: 'drawer', label: a('drawer'), value: <bdi>{cheque.drawer_name}</bdi> },
            { key: 'due', label: a('due'), value: date(cheque.due_date) },
            { key: 'amount', label: a('amount'), value: <Amount value={cheque.amount} /> },
            { key: 'currency', label: a('currency'), value: code(cheque.currency) },
            { key: 'ourBank', label: a('depositedIn'), value: status === 'in_hand' ? null : cheque.deposited_in },
            { key: 'voucher', label: a('voucher'), value: code(cheque.voucher) },
          ]}
        />
      }
      lines={<PlaceholderTable caption={a('history')} columns={columns} rows={history} />}
    />
  );
}

export const f3: FlowStep[] = [
  { slug: 'invoice-form', code: 'S3-06', Page: InvoiceDraft },
  { slug: 'invoice', code: 'S3-09', Page: Invoice },
  { slug: 'receipt', code: 'S3-13', Page: Receipt },
  { slug: 'voucher', code: 'S3-15', Page: Voucher },
  { slug: 'cheque', code: 'S3-17', Page: (props) => <Cheque {...props} status='in_hand' /> },
  { slug: 'cheque-deposited', code: 'S3-17', Page: (props) => <Cheque {...props} status='deposited' /> },
  { slug: 'cheque-collected', code: 'S3-17', Page: (props) => <Cheque {...props} status='collected' /> },
  { slug: 'cheque-bounced', code: 'S3-17', Page: (props) => <Cheque {...props} status='bounced' /> },
];
