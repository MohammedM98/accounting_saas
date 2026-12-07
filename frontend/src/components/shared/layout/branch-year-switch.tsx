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

function stored(value: string | null, options: SwitchOption[] | undefined, fallback: number | null, allowAll: boolean) {
  if (value === ALL && allowAll) return null;
  const id = value === null ? NaN : Number(value);
  // Until the list arrives a stored id is trusted, so pages do not load once with the fallback and again with it.
  if (options ? options.some((o) => o.id === id) : Number.isInteger(id)) return id;
  // A default branch that left the list (switched off since) gives way to "كل الفروع".
  return allowAll && options && !options.some((o) => o.id === fallback) ? null : fallback;
}

type Lists = Pick<BranchYearSwitchProps, 'branches' | 'years' | 'defaultBranchId' | 'defaultYearId'>;

function resolve(raw: { branch: string | null; year: string | null }, lists: Lists): BranchYear {
  return {
    branchId: stored(raw.branch, lists.branches, lists.defaultBranchId, true),
    yearId: stored(raw.year, lists.years, lists.defaultYearId, false),
  };
}

/** The stored choice of a user, checked against the lists; what the shell reads to set the filters. */
export function readBranchYear(userId: number, lists: Lists): BranchYear {
  return resolve({ branch: read(storageKey('branch', userId)), year: read(storageKey('year', userId)) }, lists);
}

export function BranchYearSwitch({ userId, branches, years, defaultBranchId, defaultYearId, onChange, className }: BranchYearSwitchProps) {
  const { t } = useTranslation();
  // What this visit picked, over what is stored. The value is worked out on every render, so a list
  // that arrives later (the years after the branches) still finds the stored choice.
  // Kept with its user id, so another user signing in without a reload starts from their own choice.
  const [state, setPicked] = useState<{ userId: number; branch?: string; year?: string }>({ userId });
  const picked = state.userId === userId ? state : { userId };
  const choice = resolve(
    {
      branch: picked.branch ?? read(storageKey('branch', userId)),
      year: picked.year ?? read(storageKey('year', userId)),
    },
    { branches, years, defaultBranchId, defaultYearId },
  );

  if (!branches && !years) return null;

  // Each select stores only its own value: a branch change leaves the year on its default.
  const change = (what: 'branch' | 'year', value: string) => {
    setPicked({ ...picked, [what]: value });
    write(storageKey(what, userId), value);
    onChange?.(what === 'branch' ? { ...choice, branchId: value === ALL ? null : Number(value) } : { ...choice, yearId: Number(value) });
  };

  return (
    <div className={cn('flex items-center gap-2', className)}>
      {branches && (
        <Select.Root
          size='xsmall'
          value={choice.branchId === null ? ALL : String(choice.branchId)}
          onValueChange={(value) => change('branch', value)}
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
          onValueChange={(value) => change('year', value)}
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
export function BranchYearSwitchSkeleton({ className, withYear = true }: { className?: string; withYear?: boolean }) {
  const { t } = useTranslation();
  return (
    <div className={cn('flex items-center gap-2', className)} data-testid='branch-year-switch-skeleton' aria-busy='true'>
      <span className='sr-only'>{t('shell.loading')}</span>
      <div className='h-8 w-36 rounded-lg bg-bg-soft-200' aria-hidden />
      {withYear && <div className='h-8 w-28 rounded-lg bg-bg-soft-200' aria-hidden />}
    </div>
  );
}
