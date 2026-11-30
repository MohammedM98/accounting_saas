import { RiMenuLine } from '@remixicon/react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import * as CompactButton from '@/components/ui/compact-button';
import { cn } from '@/utils/cn';

// The top bar across the content panel (S1-06 part 1), from start to end: the sidebar toggle (phone
// and tablet), the company name, the branch and year switch, the user menu at the end. The page
// title is not here: it belongs to the page's PageHeader. On a phone the switch moves to the drawer.

type TopBarProps = {
  /** `company.name`; null for the platform owner. */
  companyName: string | null;
  /** Opens the drawer; the toggle is drawn below the lg breakpoint only, and not at all without it. */
  onMenu?: () => void;
  menuOpen?: boolean;
  /** `BranchYearSwitch`, hidden below md (it is at the top of the drawer there). */
  switches?: ReactNode;
  /** `UserMenu`. */
  userMenu: ReactNode;
  className?: string;
};

const frame = 'flex h-14 items-center gap-3 border-b border-stroke-soft-200 px-4 sm:px-5';

export function TopBar({ companyName, onMenu, menuOpen, switches, userMenu, className }: TopBarProps) {
  const { t } = useTranslation();
  return (
    <header className={cn(frame, className)}>
      {onMenu && (
        <CompactButton.Root
          variant='ghost'
          size='large'
          className='lg:hidden'
          onClick={onMenu}
          aria-label={t('shell.topBar.openMenu')}
          aria-expanded={menuOpen}
        >
          <CompactButton.Icon as={RiMenuLine} />
        </CompactButton.Root>
      )}
      <p className='min-w-0 flex-1 truncate text-label-md text-text-strong-950'>{companyName && <bdi>{companyName}</bdi>}</p>
      {switches && <div className='max-md:hidden'>{switches}</div>}
      {userMenu}
    </header>
  );
}

/** The bar's height and its two ends, while `GET /api/v1/me` loads. */
export function TopBarSkeleton({ className }: { className?: string }) {
  const { t } = useTranslation();
  return (
    <div className={cn(frame, className)} data-testid='top-bar-skeleton' aria-busy='true'>
      <span className='sr-only'>{t('shell.loading')}</span>
      <div className='h-4 w-40 rounded-md bg-bg-soft-200' aria-hidden />
      <div className='flex-1' aria-hidden />
      <div className='size-8 rounded-full bg-bg-soft-200' aria-hidden />
    </div>
  );
}
