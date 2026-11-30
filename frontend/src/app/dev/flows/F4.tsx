import { useTranslation } from 'react-i18next';
import * as Hint from '@/components/ui/hint';
import { formatMoney } from '@/lib/money';
import { paymentVoucher, purchaseInvoice } from '@/test/mocks/flows';
import { InvoiceForm, InvoiceView, VoucherForm, VoucherView } from './documents';
import { ltr, NextButton, type FlowStep, type StepProps } from './flow';

// F4 Purchase to payment (plan B11): the purchase invoice (S3-08), approved (S3-09), the payment
// voucher against it (S3-14), posted (S3-15).

function useF4() {
  const { t } = useTranslation();
  return (key: string, options?: Record<string, unknown>) => t(`dev.flows.f4.${key}`, options ?? {});
}

function InvoiceDraft({ to }: StepProps) {
  const a = useF4();
  return <InvoiceForm title={a('invoiceTitle')} partnerLabel={a('supplier')} invoice={{ ...purchaseInvoice, number: null }} main={<NextButton to={to('invoice')}>{a('approve')}</NextButton>} />;
}

function Invoice({ to }: StepProps) {
  const a = useF4();
  return <InvoiceView title={a('invoiceTitle')} partnerLabel={a('supplier')} invoice={purchaseInvoice} status='approved' actions={<NextButton to={to('payment')}>{a('pay')}</NextButton>} />;
}

function Payment({ to }: StepProps) {
  const a = useF4();
  return (
    <VoucherForm
      title={a('paymentTitle')}
      partnerLabel={a('supplier')}
      voucher={paymentVoucher}
      method='cash'
      main={<NextButton to={to('voucher')}>{a('post')}</NextButton>}
      // V-29: what the cash box holds, from the preview.
      extra={<Hint.Root>{a('available', { amount: ltr(formatMoney(paymentVoucher.cash_available, 2)) })}</Hint.Root>}
    />
  );
}

function Voucher() {
  const a = useF4();
  return <VoucherView title={a('paymentTitle')} partnerLabel={a('supplier')} voucher={paymentVoucher} method='cash' posted={paymentVoucher.posted} />;
}

export const f4: FlowStep[] = [
  { slug: 'invoice-form', code: 'S3-08', Page: InvoiceDraft },
  { slug: 'invoice', code: 'S3-09', Page: Invoice },
  { slug: 'payment', code: 'S3-14', Page: Payment },
  { slug: 'voucher', code: 'S3-15', Page: Voucher },
];
