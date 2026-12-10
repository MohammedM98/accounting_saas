import { Trans, useTranslation } from 'react-i18next';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { formatDate } from '@/lib/date';
import { formatMoney } from '@/lib/money';
import { usePostPreview } from './api';
import type { EntryPayload } from './schema';

// The posting confirmation of S2-06 part 3: what will be booked, in one sentence whose date is the saved
// entry's and whose period, total and line count are the preview's (`POST …/preview`), never the browser's.
// Focus starts on "إلغاء"; Escape cancels; "ترحيل" posts.

export type PostDialogProps = {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  /** What was saved, read by the preview while the dialog is open. */
  body: EntryPayload;
  /** The base currency's decimal places. */
  places: number;
  onConfirm: () => Promise<unknown>;
};

export function PostDialog({ open, onOpenChange, body, places, onConfirm }: PostDialogProps) {
  const { t } = useTranslation();
  const preview = usePostPreview(open ? body : null);
  const data = preview.data;
  const sentence = data ? (
    <Trans
      i18nKey='journal.form.postBody'
      values={{ date: formatDate(body.entry_date), period: data.period?.name ?? '—', total: formatMoney(data.total_debit, places), count: data.lines.length }}
      components={{ num: <bdi dir='ltr' /> }}
    />
  ) : preview.isError ? (
    t('journal.form.postBodyPlain')
  ) : (
    t('journal.form.postLoading')
  );
  return (
    <ConfirmDialog
      open={open}
      onOpenChange={onOpenChange}
      title={t('journal.form.postTitle')}
      body={<span aria-busy={preview.isFetching || undefined}>{sentence}</span>}
      confirmLabel={t('journal.form.post')}
      onConfirm={onConfirm}
    />
  );
}
