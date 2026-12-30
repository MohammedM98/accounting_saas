import { RiLockLine } from '@remixicon/react';
import { useTranslation } from 'react-i18next';
import * as Badge from '@/components/ui/status-badge';
import { cn } from '@/utils/cn';

// StatusBadge (conventions C6, ui-prompts UI-4): the state of a document or a record, as its word
// from `ar.json` (glossary C9, screens S3 1.2, S5 1.3) in the soft colour of its meaning. The word
// is the badge; the colour only repeats it. One of the 14 shared components.

/** Every kind and its states, as the API names them (docs/database.md). */
export const STATUS_STATES = {
  entry: ['draft', 'posted', 'reversed'],
  invoice: ['draft', 'approved', 'partially_paid', 'paid', 'cancelled'],
  voucher: ['draft', 'posted', 'reversed'],
  cheque_in: ['in_hand', 'deposited', 'collected', 'bounced'],
  cheque_out: ['issued', 'cleared', 'returned'],
  period: ['open', 'locked'],
  year: ['open', 'closed'],
  subscription: ['trial', 'active', 'expired', 'suspended'],
  user: ['active', 'inactive'],
  record: ['active', 'inactive'],
  /** An account's place in the tree (S2-01): a group holds others, a final account takes lines. */
  account_kind: ['group', 'final'],
  /** A cost center's place in its tree (S2-08), with the same two words of its own. */
  center_kind: ['group', 'final'],
  session: ['current'],
  /** A party's kinds (S3-01): one badge each, both for a party that is both. */
  partner_kind: ['customer', 'supplier'],
  /** A customer's balance above its credit limit (S3-01), a one-word kind: nothing while within. */
  credit: ['over_limit'],
  /** A tax the settings of S1-12 name as a default (S3-03): one badge each, both for the seeded VAT16. */
  tax_default: ['default_sales', 'default_purchase'],
  /** A cash account's type (S3-04): a cash box or a bank account. */
  cash_account: ['cash', 'bank'],
  two_factor: ['enabled', 'disabled'],
  /** The 14 values of `audit_logs.event` (S1-13). */
  audit_event: ['created', 'updated', 'deleted', 'posted', 'reversed', 'approved', 'locked', 'unlocked', 'closed', 'login', 'login_failed', 'logout', 'exported', 'imported'],
} as const;

export type StatusKind = keyof typeof STATUS_STATES;
export type StatusState<K extends StatusKind> = (typeof STATUS_STATES)[K][number];

type Meaning = 'done' | 'waiting' | 'problem' | 'quiet' | 'locked' | 'draft' | 'label';

// What each state means to the person reading the list: done (green), waiting on money or a step
// (amber), a problem to act on (red), finished with nothing to do (grey), not yet final (outlined);
// a label is no state at all (a group account), outlined with no dot, so it never reads as "معطَّل";
// locked (a locked period, a closed year) is the grey of `faded` with a lock in place of the dot, so it
// never reads as "معطَّل" either (ui-prompts: `locked` is an alias of `faded`).
const MEANING: Record<StatusState<StatusKind>, Meaning> = {
  draft: 'draft',
  posted: 'done',
  reversed: 'quiet',
  approved: 'waiting',
  partially_paid: 'waiting',
  paid: 'done',
  cancelled: 'quiet',
  in_hand: 'waiting',
  deposited: 'waiting',
  collected: 'done',
  bounced: 'problem',
  issued: 'waiting',
  cleared: 'done',
  returned: 'problem',
  open: 'done',
  locked: 'locked',
  closed: 'locked',
  trial: 'waiting',
  active: 'done',
  expired: 'problem',
  suspended: 'problem',
  inactive: 'quiet',
  current: 'done',
  enabled: 'done',
  disabled: 'quiet',
  group: 'label',
  final: 'label',
  customer: 'label',
  supplier: 'label',
  over_limit: 'problem',
  default_sales: 'label',
  default_purchase: 'label',
  cash: 'label',
  bank: 'label',
  // The audit events this table does not share with a document (an audit event is quiet: see below).
  created: 'quiet',
  updated: 'quiet',
  deleted: 'quiet',
  unlocked: 'quiet',
  login: 'quiet',
  login_failed: 'problem',
  logout: 'quiet',
  exported: 'quiet',
  imported: 'quiet',
};

const LOOK = {
  done: { variant: 'light', status: 'completed' },
  waiting: { variant: 'light', status: 'pending' },
  problem: { variant: 'light', status: 'failed' },
  quiet: { variant: 'light', status: 'disabled' },
  locked: { variant: 'light', status: 'disabled' },
  draft: { variant: 'stroke', status: 'disabled' },
  label: { variant: 'stroke', status: 'disabled' },
} as const;

export type StatusBadgeProps = {
  [K in StatusKind]: {
    kind: K;
    state: StatusState<K>;
    /** The calculated "متأخرة", beside an invoice's state (S3 1.2). */
    overdue?: K extends 'invoice' ? boolean : never;
    /** "متأخرة" under the state, not beside it, in a list's narrow column. */
    stacked?: boolean;
  };
}[StatusKind];

export function StatusBadge({ kind, state, overdue = false, stacked = false }: StatusBadgeProps) {
  const { t } = useTranslation();
  // An audit event is a record of what happened, not a state to act on: every one is quiet but a
  // failed sign-in, whatever colour the same word has on a document.
  const meaning: Meaning = kind === 'audit_event' ? (state === 'login_failed' ? 'problem' : 'quiet') : MEANING[state];
  const badge = (
    <Badge.Root {...LOOK[meaning]}>
      {meaning === 'locked' ? <Badge.Icon as={RiLockLine} aria-hidden /> : meaning !== 'label' && <Badge.Dot />}
      {t(`status.${kind}.${state}`)}
    </Badge.Root>
  );
  if (!overdue) return badge;
  return (
    <span className={cn('inline-flex', stacked ? 'flex-col items-start gap-0.5 py-1' : 'items-center gap-1.5')}>
      {badge}
      <Badge.Root variant='light' status='failed'>
        <Badge.Dot />
        {t('status.overdue')}
      </Badge.Root>
    </span>
  );
}
