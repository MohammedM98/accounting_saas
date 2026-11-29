import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import * as Select from '@/components/ui/select';
import { cn } from '@/utils/cn';

// The branch and fiscal-year switch of the top bar (S1-06 parts 1 and 2; screens S1, point 11).
// The choice is a default only, kept in this browser per user id and never sent to the server.
// Each select is hidden while its list is not given (PK-03 serves the branches, PK-04 the years).

export type SwitchOption = { id: number; name: string };
export type BranchYear = { branchId: number | null; yearId: number | null };

type BranchYearSwitchProps = {
  userId: number;
  branches?: SwitchOption[];
  years?: SwitchOption[];
  /** `user.branch_id`; null means "كل الفروع". */
  defaultBranchId: number | null;
  /** The year that contains today, else the latest open year (worked out by the shell). */
  defaultYearId: number | null;
  /** Told after each change, so the page reloads its data with the new default. */
  onChange?: (choice: BranchYear) => void;
  className?: string;
};

const ALL = 'all';
const storageKey = (what: 'branch' | 'year', userId: number) => `shell.${what}.${userId}`;

// The browser may refuse storage (a private window, blocked site data): the choice then lasts the visit.
function read(key: string): string | null {
  try {
    return localStorage.getItem(key);
  } catch {
    return null;
  }
}

function write(key: string, value: string) {
  try {
    localStorage.setItem(key, value);
  } catch {
    // Kept for this visit only.
  }
}

function stored(key: string, options: SwitchOption[] | undefined, fallback: number | null, allowAll: boolean) {
  const value = read(key);
  if (value === ALL && allowAll) return null;
  const id = value === null ? NaN : Number(value);
  return options?.some((o) => o.id === id) ? id : fallback;
}

/** The stored choice of a user, checked against the lists; what the shell reads to set the filters. */
export function readBranchYear(
  userId: number,
  lists: Pick<BranchYearSwitchProps, 'branches' | 'years' | 'defaultBranchId' | 'defaultYearId'>,
): BranchYear {
  return {
    branchId: stored(storageKey('branch', userId), lists.branches, lists.defaultBranchId, true),
    yearId: stored(storageKey('year', userId), lists.years, lists.defaultYearId, false),
  };
}

export function BranchYearSwitch({ userId, branches, years, defaultBranchId, defaultYearId, onChange, className }: BranchYearSwitchProps) {
  const { t } = useTranslation();
  const [choice, setChoice] = useState(() => readBranchYear(userId, { branches, years, defaultBranchId, defaultYearId }));

  if (!branches && !years) return null;

  const change = (next: BranchYear) => {
    setChoice(next);
    write(storageKey('branch', userId), next.branchId === null ? ALL : String(next.branchId));
    if (next.yearId !== null) write(storageKey('year', userId), String(next.yearId));
    onChange?.(next);
  };

  return (
    <div className={cn('flex items-center gap-2', className)} data-shell-switch>
      {branches && (
        <Select.Root
          size='xsmall'
          value={choice.branchId === null ? ALL : String(choice.branchId)}
          onValueChange={(value) => change({ ...choice, branchId: value === ALL ? null : Number(value) })}
        >
          <Select.Trigger aria-label={t('shell.switch.branch')} className='w-auto min-w-36'>
            <Select.Value />
          </Select.Trigger>
          <Select.Content>
            <Select.Item value={ALL}>{t('shell.switch.allBranches')}</Select.Item>
            {branches.map((branch) => (
              <Select.Item key={branch.id} value={String(branch.id)}>
                <bdi>{branch.name}</bdi>
              </Select.Item>
            ))}
          </Select.Content>
        </Select.Root>
      )}
      {years && (
        <Select.Root
          size='xsmall'
          value={choice.yearId === null ? undefined : String(choice.yearId)}
          onValueChange={(value) => change({ ...choice, yearId: Number(value) })}
        >
          <Select.Trigger aria-label={t('shell.switch.year')} className='w-auto min-w-28'>
            <Select.Value placeholder={t('shell.switch.year')} />
          </Select.Trigger>
          <Select.Content>
            {years.map((year) => (
              <Select.Item key={year.id} value={String(year.id)}>
                <bdi>{year.name}</bdi>
              </Select.Item>
            ))}
          </Select.Content>
        </Select.Root>
      )}
    </div>
  );
}

/** Two select-sized blocks while the lists load. */
export function BranchYearSwitchSkeleton({ className }: { className?: string }) {
  const { t } = useTranslation();
  return (
    <div className={cn('flex items-center gap-2', className)} data-testid='branch-year-switch-skeleton' aria-busy='true'>
      <span className='sr-only'>{t('shell.loading')}</span>
      <div className='h-8 w-36 rounded-lg bg-bg-soft-200' aria-hidden />
      <div className='h-8 w-28 rounded-lg bg-bg-soft-200' aria-hidden />
    </div>
  );
}
