import { RiArrowDownSLine, RiMenuLine, RiNotification3Line } from '@remixicon/react';

import * as Button from '@/components/ui/button';
import * as CompactButton from '@/components/ui/compact-button';
import * as Dropdown from '@/components/ui/dropdown';

export function TopBar({ title, hint, onMenu }: { title: string; hint?: string; onMenu: () => void }) {
  return (
    <header className='mb-3 flex flex-wrap items-center gap-3 border-b border-stroke-soft-200 px-4 py-4 sm:px-5'>
      <CompactButton.Root variant='stroke' size='large' className='max-sm:me-auto lg:hidden' onClick={onMenu} aria-label='فتح القائمة'>
        <CompactButton.Icon as={RiMenuLine} />
      </CompactButton.Root>
      <div className='min-w-0 flex-1 max-sm:order-last max-sm:basis-full'>
        <h1 className='text-title-h6 sm:text-title-h5'>{title}</h1>
        {hint && <p className='mt-0.5 text-paragraph-sm text-text-sub-600'>{hint}</p>}
      </div>

      <Dropdown.Root>
        <Dropdown.Trigger asChild>
          <Button.Root variant='neutral' mode='stroke' size='xsmall'>
            السنة المالية <span className='num'>2027</span>
            <Button.Icon as={RiArrowDownSLine} />
          </Button.Root>
        </Dropdown.Trigger>
        <Dropdown.Content align='end'>
          <Dropdown.Item><span className='num'>2027</span> مفتوحة</Dropdown.Item>
          <Dropdown.Item><span className='num'>2026</span> مقفلة</Dropdown.Item>
        </Dropdown.Content>
      </Dropdown.Root>

      <CompactButton.Root variant='stroke' size='large' aria-label='الإشعارات'>
        <CompactButton.Icon as={RiNotification3Line} />
      </CompactButton.Root>

      <button type='button' className='flex items-center gap-2 rounded-lg p-1 pe-2 hover:bg-bg-weak-50' aria-label='حساب المستخدم: سلمى الخطيب'>
        <span className='flex size-7 items-center justify-center rounded-full bg-bg-soft-200 text-label-xs text-text-sub-600' aria-hidden>س</span>
        <span className='text-label-sm max-sm:hidden'>سلمى الخطيب</span>
      </button>
    </header>
  );
}
