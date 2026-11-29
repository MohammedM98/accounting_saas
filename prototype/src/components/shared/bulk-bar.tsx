import * as React from 'react';
import { RiCloseLine } from '@remixicon/react';

import * as CompactButton from '@/components/ui/compact-button';

// Floats over the bottom of a table while rows are selected. Safe bulk actions only.
export function BulkBar({ count, onClear, children }: { count: number; onClear: () => void; children: React.ReactNode }) {
  if (count === 0) return null;
  return (
    <div
      role='toolbar'
      aria-label='إجراءات على الصفوف المحددة'
      className='sticky bottom-4 z-10 mx-auto -mt-16 mb-4 flex w-fit max-w-[calc(100%-2rem)] items-center gap-1 overflow-x-auto rounded-xl bg-bg-white-0 p-1.5 shadow-regular-md ring-1 ring-inset ring-stroke-soft-200'
    >
      <span className='whitespace-nowrap px-2.5 text-label-sm' aria-live='polite'>
        <span className='num'>{count}</span> محددة
      </span>
      <span className='h-5 w-px bg-stroke-soft-200' aria-hidden />
      {children}
      <span className='h-5 w-px bg-stroke-soft-200' aria-hidden />
      <CompactButton.Root variant='ghost' size='large' onClick={onClear} aria-label='إلغاء التحديد'>
        <CompactButton.Icon as={RiCloseLine} />
      </CompactButton.Root>
    </div>
  );
}
