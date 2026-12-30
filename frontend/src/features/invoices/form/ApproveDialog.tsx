import { Trans, useTranslation } from 'react-i18next';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { REFUSED } from '@/components/shared/layout/document-form-page';
import { formatDate } from '@/lib/date';
import type { Invoice } from './api';

// The approval's confirmation of S3-06 part 3: what will be booked for the saved draft. Its amounts, the
// period and the credit warning are the preview's and join with PK-07-P4-03; until then it names none.
// Focus starts on "إلغاء"; Escape cancels; "اعتماد" approves. A refusal closes it and is said on the form.

export function ApproveDialog({ open, onOpenChange, invoice, onConfirm }: { open: boolean; onOpenChange: (open: boolean) => void; invoice: Invoice; onConfirm: () => Promise<unknown> }) {
  const { t } = useTranslation();
  return (
    <ConfirmDialog
      open={open}
      onOpenChange={onOpenChange}
      title={t('invoices.form.approveTitle')}
      body={
        <Trans
          i18nKey='invoices.form.approveBody'
          values={{ date: formatDate(invoice.invoice_date), customer: invoice.partner.name }}
          components={{ num: <bdi dir='ltr' />, name: <bdi /> }}
        />
      }
      confirmLabel={t('invoices.form.approve')}
      onConfirm={onConfirm}
      returnFocus={() => document.querySelector<HTMLElement>(`main ${REFUSED}`)}
    />
  );
}
