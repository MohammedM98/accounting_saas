import { useId, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { DateInput } from '@/components/shared/date-input';
import { EntityPicker, type Entity } from '@/components/shared/entity-picker';
import type { QuickRange } from '@/components/shared/filter-bar';
import * as Button from '@/components/ui/button';
import * as Label from '@/components/ui/label';
import * as Select from '@/components/ui/select';

// The report bar every report copies (S2-09 part 1, conventions C6): the date range with its quick
// choices, the branch, the cost center where the report uses it, the currency view (the base currency,
// disabled in version 1), then the report's own fields. It holds no value of its own: the report's page
// keeps the choices and runs the report on "عرض" (ReportPage's form), so nothing reloads while the user
// is still choosing. The quick choices' dates come from the screen, which takes them from the server
// (the periods) or the shell (its fiscal year); the bar works out no date.

export type ReportChoices = { date_from: string; date_to: string; branch_id: string; cost_center_id: string };

export type ReportBarProps = {
  value: ReportChoices;
  onChange: (next: Partial<ReportChoices>) => void;
  /** The quick choices' dates; a choice whose dates are not known (yet) is disabled. */
  quick: Record<QuickRange, { from: string; to: string } | null>;
  /** The active branches; "الكل" is the empty value. */
  branches: { id: number; name: string }[];
  /** Shows the cost center (a report that reads it). */
  costCenter?: boolean;
  /** The server's refusal of a choice, by field: shown under it. */
  errors?: Partial<Record<keyof ReportChoices, string>>;
  /** The report's own fields, after the shared ones (the ledger's account). */
  children?: ReactNode;
};

const ALL = '__all';

/** One field of the bar: its label above it, its refusal under it. */
export function ReportField({ id, label, error, wide, children }: { id: string; label: string; error?: string; wide?: boolean; children: ReactNode }) {
  return (
    <div className={wide ? 'flex flex-col gap-1 md:w-64 max-md:w-full' : 'flex flex-col gap-1 max-md:w-full'}>
      <Label.Root htmlFor={id}>{label}</Label.Root>
      {children}
      {error && (
        <p id={`${id}-error`} className='text-paragraph-xs text-error-base'>
          {error}
        </p>
      )}
    </div>
  );
}

export function ReportBar({ value, onChange, quick, branches, costCenter = false, errors = {}, children }: ReportBarProps) {
  const { t } = useTranslation();
  const id = useId();
  const rangeError = errors.date_to ?? errors.date_from;
  const rangeErrorId = `${id}-range-error`;

  return (
    <>
      <div role='group' aria-labelledby={`${id}-range`} className='flex flex-col gap-1 max-md:w-full'>
        <span id={`${id}-range`} className='text-label-sm text-text-strong-950'>
          {t('reports.bar.range')}
        </span>
        <div className='flex flex-wrap items-center gap-2'>
          {/* Two dates of ten figures each: a fixed width, so the bar keeps its row on a desktop. */}
          <div className='grid grid-cols-[1fr_auto_1fr] items-center gap-2 md:w-84 max-md:w-full'>
            <DateInput
              size='small'
              aria-label={t('filters.from')}
              aria-invalid={errors.date_from ? true : undefined}
              aria-describedby={errors.date_from ? rangeErrorId : undefined}
              value={value.date_from}
              onChange={(date_from) => onChange({ date_from })}
            />
            <span aria-hidden className='text-text-soft-400'>
              –
            </span>
            <DateInput
              size='small'
              aria-label={t('filters.to')}
              aria-invalid={errors.date_to ? true : undefined}
              aria-describedby={errors.date_to ? rangeErrorId : undefined}
              value={value.date_to}
              onChange={(date_to) => onChange({ date_to })}
            />
          </div>
          <div className='flex flex-wrap items-center gap-1'>
            {(Object.keys(quick) as QuickRange[]).map((key) => {
              const range = quick[key];
              return (
                <Button.Root
                  key={key}
                  type='button'
                  variant='neutral'
                  mode='ghost'
                  size='xsmall'
                  disabled={!range}
                  onClick={() => range && onChange({ date_from: range.from, date_to: range.to })}
                >
                  {t(`filters.quick.${key}`)}
                </Button.Root>
              );
            })}
          </div>
        </div>
        {rangeError && (
          <p id={rangeErrorId} role='alert' className='text-paragraph-xs text-error-base'>
            {rangeError}
          </p>
        )}
      </div>

      <ReportField id={`${id}-branch`} label={t('reports.bar.branch')} error={errors.branch_id}>
        <Select.Root value={value.branch_id || ALL} onValueChange={(branch) => onChange({ branch_id: branch === ALL ? '' : branch })} size='small'>
          <Select.Trigger id={`${id}-branch`} className='md:w-44'>
            <Select.Value />
          </Select.Trigger>
          <Select.Content>
            <Select.Item value={ALL}>{t('reports.bar.allBranches')}</Select.Item>
            {branches.map((branch) => (
              <Select.Item key={branch.id} value={String(branch.id)}>
                {branch.name}
              </Select.Item>
            ))}
          </Select.Content>
        </Select.Root>
      </ReportField>

      {costCenter && (
        <ReportField id={`${id}-center`} label={t('reports.bar.costCenter')} error={errors.cost_center_id}>
          <EntityPicker<Entity & Record<string, unknown>>
            id={`${id}-center`}
            size='small'
            placeholder={t('reports.bar.allCenters')}
            endpoint='/api/v1/cost-centers'
            display={{ code: 'code', name: 'name' }}
            value={value.cost_center_id || null}
            onChange={(center) => onChange({ cost_center_id: center ? String(center.id) : '' })}
            aria-invalid={errors.cost_center_id ? true : undefined}
            aria-describedby={errors.cost_center_id ? `${id}-center-error` : undefined}
            className='md:w-48'
          />
        </ReportField>
      )}

      {/* The currency view: the base currency only in version 1 (S2-09 part 1). */}
      <ReportField id={`${id}-currency`} label={t('reports.bar.currency')}>
        <Select.Root value='base' disabled size='small'>
          <Select.Trigger id={`${id}-currency`} className='md:w-36'>
            <Select.Value />
          </Select.Trigger>
          <Select.Content>
            <Select.Item value='base'>{t('reports.bar.baseCurrency')}</Select.Item>
          </Select.Content>
        </Select.Root>
      </ReportField>

      {children}
    </>
  );
}
