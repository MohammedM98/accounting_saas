import * as Badge from '@/components/ui/badge';

// One place that maps a document state to its Arabic label and colour.
const states = {
  draft: { label: 'مسودة', color: 'gray' },
  approved: { label: 'معتمدة', color: 'blue' },
  partially_paid: { label: 'مدفوعة جزئياً', color: 'orange' },
  paid: { label: 'مدفوعة', color: 'green' },
  overdue: { label: 'متأخرة', color: 'red' },
  cancelled: { label: 'ملغاة', color: 'gray' },
} as const;

export type DocumentState = keyof typeof states;

export function DocumentStatus({ state }: { state: DocumentState }) {
  const { label, color } = states[state];
  return (
    <Badge.Root variant='lighter' color={color} size='medium'>
      <Badge.Dot />
      {label}
    </Badge.Root>
  );
}
