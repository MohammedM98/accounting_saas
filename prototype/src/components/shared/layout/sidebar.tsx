import * as React from 'react';
import {
  RiArrowLeftSLine, RiBankCardLine, RiBarChartBoxLine, RiBookOpenLine, RiDashboardLine, RiExpandUpDownLine,
  RiFileList3Line, RiGitMergeLine, RiGroupLine, RiPercentLine, RiQuestionLine, RiReceiptLine, RiScales3Line,
  RiSearchLine, RiSettings3Line, RiShoppingBag3Line, RiWallet3Line, type RemixiconComponentType,
} from '@remixicon/react';

import * as Badge from '@/components/ui/badge';
import * as Kbd from '@/components/ui/kbd';
import * as LinkButton from '@/components/ui/link-button';
import { cn } from '@/utils/cn';

type Item = { label: string; icon: RemixiconComponentType; active?: boolean; count?: number; countLabel?: string };

const groups: { label: string; items: Item[] }[] = [
  {
    label: 'العمل اليومي',
    items: [
      { label: 'لوحة المعلومات', icon: RiDashboardLine },
      { label: 'فواتير المبيعات', icon: RiReceiptLine, active: true, count: 3, countLabel: 'مسودات' },
      { label: 'فواتير المشتريات', icon: RiShoppingBag3Line },
      { label: 'سندات القبض والصرف', icon: RiWallet3Line },
      { label: 'الشيكات', icon: RiBankCardLine, count: 2, countLabel: 'تستحق هذا الأسبوع' },
      { label: 'العملاء والموردون', icon: RiGroupLine },
    ],
  },
  {
    label: 'المحاسبة',
    items: [
      { label: 'قيود اليومية', icon: RiFileList3Line },
      { label: 'شجرة الحسابات', icon: RiGitMergeLine },
      { label: 'دفتر الأستاذ', icon: RiBookOpenLine },
    ],
  },
  {
    label: 'التقارير',
    items: [
      { label: 'ميزان المراجعة', icon: RiScales3Line },
      { label: 'قائمة الدخل', icon: RiBarChartBoxLine },
      { label: 'تقرير الضريبة', icon: RiPercentLine },
    ],
  },
];

const footer: Item[] = [
  { label: 'الإعدادات', icon: RiSettings3Line },
  { label: 'المساعدة', icon: RiQuestionLine },
];

function NavItem({ item }: { item: Item }) {
  const Icon = item.icon;
  return (
    <li>
      <a
        href='#'
        aria-current={item.active ? 'page' : undefined}
        className={cn(
          'relative flex h-9 items-center gap-2.5 rounded-lg px-3 text-label-sm text-text-sub-600 transition duration-200 ease-out',
          'hover:bg-bg-soft-200/60 hover:text-text-strong-950',
          item.active && 'bg-bg-white-0 text-text-strong-950 shadow-regular-xs ring-1 ring-inset ring-stroke-soft-200 hover:bg-bg-white-0',
        )}
      >
        {item.active && <span className='absolute -start-1 top-2 h-5 w-[3px] rounded-full bg-primary-base' aria-hidden />}
        <Icon className={cn('size-5 shrink-0', item.active ? 'text-primary-base' : 'text-text-soft-400')} aria-hidden />
        <span className='flex-1 truncate'>{item.label}</span>
        {item.count !== undefined && (
          <Badge.Root variant='lighter' color={item.active ? 'teal' : 'gray'} size='medium' title={item.countLabel}>
            <span className='num'>{item.count}</span>
            <span className='sr-only'>{item.countLabel}</span>
          </Badge.Root>
        )}
      </a>
    </li>
  );
}

export function Sidebar({ className }: { className?: string }) {
  return (
    <aside className={cn('flex w-[264px] shrink-0 flex-col gap-4 px-4 py-4', className)} aria-label='القائمة الرئيسية'>
      <button
        type='button'
        className='flex items-center gap-3 rounded-xl bg-bg-white-0 p-2.5 text-start shadow-regular-xs ring-1 ring-inset ring-stroke-soft-200 transition hover:shadow-regular-sm'
      >
        <span className='flex size-9 shrink-0 items-center justify-center rounded-lg bg-primary-base text-label-md text-static-white' aria-hidden>
          ن
        </span>
        <span className='min-w-0 flex-1'>
          <span className='block truncate text-label-sm'>شركة النور للتجارة</span>
          <span className='block truncate text-paragraph-xs text-text-sub-600'>الفرع الرئيسي</span>
        </span>
        <RiExpandUpDownLine className='size-4 text-text-soft-400' aria-hidden />
      </button>

      <label className='flex h-9 items-center gap-2 rounded-lg bg-bg-white-0 px-2.5 shadow-regular-xs ring-1 ring-inset ring-stroke-soft-200 focus-within:ring-stroke-strong-950'>
        <RiSearchLine className='size-5 text-text-soft-400' aria-hidden />
        <input
          type='search'
          placeholder='بحث'
          aria-label='بحث في المستندات والحسابات'
          className='min-w-0 flex-1 bg-transparent text-paragraph-sm outline-none placeholder:text-text-soft-400'
        />
        <Kbd.Root><span className='num'>Ctrl K</span></Kbd.Root>
      </label>

      <nav className='-mx-1 flex-1 space-y-5 overflow-y-auto px-1'>
        {groups.map((group) => (
          <div key={group.label}>
            <h2 className='mb-1.5 px-3 text-paragraph-xs text-text-soft-400'>{group.label}</h2>
            <ul className='space-y-0.5'>{group.items.map((item) => <NavItem key={item.label} item={item} />)}</ul>
          </div>
        ))}
      </nav>

      <ul className='space-y-0.5'>{footer.map((item) => <NavItem key={item.label} item={item} />)}</ul>

      <div className='rounded-xl bg-bg-white-0 p-3 shadow-regular-xs ring-1 ring-inset ring-stroke-soft-200'>
        <p className='text-label-sm'>الفترة التجريبية</p>
        <p className='mt-0.5 text-paragraph-xs text-text-sub-600'>
          بقي <span className='num'>9</span> أيام، ثم يصبح الحساب للقراءة فقط
        </p>
        <LinkButton.Root variant='primary' size='small' className='mt-2'>
          اختر باقة
          <LinkButton.Icon as={RiArrowLeftSLine} />
        </LinkButton.Root>
      </div>
    </aside>
  );
}
