import * as React from 'react';
import {
  RiAddLine, RiArrowLeftSLine, RiArrowRightSLine, RiDeleteBinLine, RiDownloadLine, RiEqualizer2Line,
  RiFilter3Line, RiLayoutColumnLine, RiMore2Fill, RiPrinterLine, RiSearchLine,
} from '@remixicon/react';

import { BulkBar } from '@/components/shared/bulk-bar';
import { DataTable, type Column } from '@/components/shared/data-table';
import { DocumentStatus } from '@/components/shared/document-status';
import { Sidebar } from '@/components/shared/layout/sidebar';
import { TopBar } from '@/components/shared/layout/top-bar';
import { StatsStrip, type Stat } from '@/components/shared/stats-strip';
import * as Button from '@/components/ui/button';
import * as CompactButton from '@/components/ui/compact-button';
import * as Dropdown from '@/components/ui/dropdown';
import * as Input from '@/components/ui/input';
import * as Pagination from '@/components/ui/pagination';
import * as Select from '@/components/ui/select';
import * as Switch from '@/components/ui/switch';
import { formatMoney } from '@/lib/format';

import { response, type Invoice } from './data';

// The screen only declares its columns; DataTable does the rest.
const columns: Column<Invoice>[] = [
  { key: 'number', header: 'رقم الفاتورة', type: 'code', sortable: true },
  { key: 'invoice_date', header: 'التاريخ', type: 'date', sortable: true },
  { key: 'partner', header: 'العميل', type: 'text', sortable: true, width: '28%' },
  { key: 'due_date', header: 'الاستحقاق', type: 'date', sortable: true },
  { key: 'total', header: 'الإجمالي', type: 'money', sortable: true },
  { key: 'paid', header: 'المدفوع', type: 'money' },
  { key: 'remaining', header: 'المتبقي', type: 'money', sortable: true },
  { key: 'status', header: 'الحالة', type: 'custom', render: (row) => <DocumentStatus state={row.status} /> },
];

const { stats: s, meta } = response;
const stats: Stat[] = [
  { label: 'عدد الفواتير', value: s.count.value, change: s.count.change, note: s.count.note, tone: 'up' },
  { label: 'إجمالي المفوتر', value: formatMoney(s.invoiced.value), unit: 'شيكل', change: s.invoiced.change, note: s.invoiced.note, tone: 'up' },
  { label: 'المحصَّل', value: formatMoney(s.collected.value), unit: 'شيكل', change: s.collected.change, note: s.collected.note, tone: 'up' },
  { label: 'المتأخر', value: formatMoney(s.overdue.value), unit: 'شيكل', change: s.overdue.change, note: s.overdue.note, tone: 'down' },
];

export default function SalesInvoicesPage() {
  const [selected, setSelected] = React.useState<Set<number>>(new Set([127, 125]));
  const [showStats, setShowStats] = React.useState(true);
  const [search, setSearch] = React.useState('');
  const [opened, setOpened] = React.useState<string | null>(null);
  const [menuOpen, setMenuOpen] = React.useState(false);

  const rows = response.data.filter((row) => !search || row.partner.includes(search) || (row.number ?? '').includes(search));
  const onlyDrafts = [...selected].every((id) => response.data.find((r) => r.id === id)?.status === 'draft');
  const pages = Math.ceil(meta.total / meta.per_page);

  return (
    <div className='flex min-h-screen'>
      <Sidebar className='sticky top-0 h-screen max-lg:hidden' />
      {menuOpen && (
        <div className='fixed inset-0 z-30 lg:hidden'>
          <button type='button' className='absolute inset-0 bg-overlay' aria-label='إغلاق القائمة' onClick={() => setMenuOpen(false)} />
          <Sidebar className='relative h-full bg-bg-weak-50 shadow-regular-md' />
        </div>
      )}

      <main className='min-w-0 flex-1 p-2 lg:ps-0'>
        <div className='relative flex min-h-[calc(100vh-1rem)] min-w-0 flex-col rounded-2xl bg-bg-white-0 shadow-regular-sm ring-1 ring-inset ring-stroke-soft-200'>
          <TopBar title='فواتير المبيعات' hint='المبالغ بالشيكل' onMenu={() => setMenuOpen(true)} />

          <div className='flex flex-wrap items-center gap-2 px-4 pb-3 sm:px-5'>
            <Input.Root size='xsmall' className='w-full sm:w-64'>
              <Input.Wrapper>
                <Input.Icon as={RiSearchLine} />
                <Input.Input
                  type='search'
                  placeholder='رقم الفاتورة أو اسم العميل'
                  aria-label='بحث في فواتير المبيعات'
                  value={search}
                  onChange={(e) => setSearch(e.target.value)}
                />
              </Input.Wrapper>
            </Input.Root>
            <Button.Root variant='neutral' mode='stroke' size='xsmall'>
              <Button.Icon as={RiFilter3Line} />
              تصفية
            </Button.Root>
            <Button.Root variant='neutral' mode='stroke' size='xsmall'>
              <Button.Icon as={RiEqualizer2Line} />
              ترتيب
            </Button.Root>
            <label className='flex items-center gap-2 px-1 text-label-sm text-text-sub-600'>
              <Switch.Root checked={showStats} onCheckedChange={setShowStats} />
              الإحصاءات
            </label>

            <div className='ms-auto flex flex-wrap items-center gap-2'>
              <Button.Root variant='neutral' mode='stroke' size='xsmall'>
                <Button.Icon as={RiLayoutColumnLine} />
                الأعمدة
              </Button.Root>
              <Button.Root variant='neutral' mode='stroke' size='xsmall'>
                <Button.Icon as={RiDownloadLine} />
                تصدير
              </Button.Root>
              <Button.Root variant='neutral' mode='filled' size='xsmall'>
                <Button.Icon as={RiAddLine} />
                فاتورة جديدة
              </Button.Root>
            </div>
          </div>

          {showStats && (
            <div className='px-4 pb-4 sm:px-5'>
              <StatsStrip stats={stats} />
            </div>
          )}

          <div className='min-w-0 flex-1 px-4 pb-20 sm:px-5'>
            {rows.length > 0 ? (
              <DataTable
                caption='فواتير المبيعات'
                columns={columns}
                rows={rows}
                selected={selected}
                onSelectedChange={setSelected}
                onRowOpen={(row) => setOpened(row.number ?? 'مسودة')}
                totals={search ? undefined : response.page_totals}
                totalsLabel='مجموع الصفحة'
                rowActions={(row) => (
                  <Dropdown.Root>
                    <Dropdown.Trigger asChild>
                      <CompactButton.Root variant='ghost' size='large' aria-label={`إجراءات الفاتورة ${row.number ?? 'المسودة'}`}>
                        <CompactButton.Icon as={RiMore2Fill} />
                      </CompactButton.Root>
                    </Dropdown.Trigger>
                    <Dropdown.Content align='end'>
                      <Dropdown.Item>فتح</Dropdown.Item>
                      <Dropdown.Item>طباعة</Dropdown.Item>
                      {row.status !== 'draft' && row.status !== 'paid' && <Dropdown.Item>تسجيل سند قبض</Dropdown.Item>}
                      {row.status !== 'draft' && <Dropdown.Item>إنشاء مرتجع</Dropdown.Item>}
                    </Dropdown.Content>
                  </Dropdown.Root>
                )}
              />
            ) : (
              <div className='flex flex-col items-center gap-3 py-16 text-center'>
                <p className='text-label-md'>لا توجد فواتير تطابق «{search}»</p>
                <p className='text-paragraph-sm text-text-sub-600'>جرّب رقم الفاتورة كاملاً أو جزءاً من اسم العميل</p>
                <Button.Root variant='neutral' mode='stroke' size='xsmall' onClick={() => setSearch('')}>مسح البحث</Button.Root>
              </div>
            )}
          </div>

          <BulkBar count={selected.size} onClear={() => setSelected(new Set())}>
            <Button.Root variant='neutral' mode='ghost' size='xsmall'>
              <Button.Icon as={RiPrinterLine} />
              طباعة
            </Button.Root>
            <Button.Root variant='neutral' mode='ghost' size='xsmall'>
              <Button.Icon as={RiDownloadLine} />
              تصدير
            </Button.Root>
            <Button.Root variant='error' mode='ghost' size='xsmall' disabled={!onlyDrafts} title={onlyDrafts ? undefined : 'تُحذف المسودات فقط'}>
              <Button.Icon as={RiDeleteBinLine} />
              حذف المسودات
            </Button.Root>
          </BulkBar>

          <footer className='flex flex-wrap items-center justify-between gap-3 rounded-b-2xl border-t border-stroke-soft-200 bg-bg-weak-50 px-4 py-3 sm:px-5'>
            <div className='flex items-center gap-2 text-paragraph-sm text-text-sub-600'>
              <span id='per-page'>الصفوف في الصفحة</span>
              <Select.Root defaultValue='10' size='xsmall' variant='compact'>
                <Select.Trigger aria-labelledby='per-page'><Select.Value /></Select.Trigger>
                <Select.Content>
                  {['10', '25', '50', '100'].map((n) => <Select.Item key={n} value={n}><span className='num'>{n}</span></Select.Item>)}
                </Select.Content>
              </Select.Root>
              <span className='max-sm:hidden'>
                <span className='num'>1–{rows.length}</span> من <span className='num'>{meta.total}</span>
              </span>
            </div>

            <Pagination.Root variant='basic'>
              <Pagination.NavButton aria-label='الصفحة السابقة' disabled><Pagination.NavIcon as={RiArrowRightSLine} /></Pagination.NavButton>
              <Pagination.Item current aria-current='page' className='bg-primary-base text-static-white ring-transparent hover:bg-primary-darker'><span className='num'>1</span></Pagination.Item>
              <Pagination.Item><span className='num'>2</span></Pagination.Item>
              <Pagination.Item className='max-sm:hidden'><span className='num'>3</span></Pagination.Item>
              <span className='px-1 text-text-soft-400' aria-hidden>…</span>
              <Pagination.Item><span className='num'>{pages}</span></Pagination.Item>
              <Pagination.NavButton aria-label='الصفحة التالية'><Pagination.NavIcon as={RiArrowLeftSLine} /></Pagination.NavButton>
            </Pagination.Root>
          </footer>

          <div aria-live='polite' className='sr-only'>{opened && `فُتحت الفاتورة ${opened}`}</div>
        </div>
      </main>
    </div>
  );
}
