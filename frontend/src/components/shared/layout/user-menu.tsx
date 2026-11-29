import { RiArrowDownSLine, RiLogoutBoxRLine, RiUserLine } from '@remixicon/react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import * as Dropdown from '@/components/ui/dropdown';
import { cn } from '@/utils/cn';

// The user menu at the end of the top bar (S1-06 part 1): the user's name and role, "حسابي" to S1-07
// and "تسجيل الخروج". The shell does the sign-out call (`POST /api/v1/logout`).

type UserMenuProps = {
  /** `user.name`. */
  name: string;
  /** `role.name_ar`; null for the platform owner, who has no company role. */
  role: string | null;
  onSignOut: () => void;
  accountTo?: string;
  className?: string;
};

function Initial({ name }: { name: string }) {
  return (
    <span
      className='flex size-8 shrink-0 items-center justify-center rounded-full bg-bg-soft-200 text-label-sm text-text-sub-600'
      aria-hidden
    >
      {Array.from(name.trim())[0]}
    </span>
  );
}

export function UserMenu({ name, role, onSignOut, accountTo = '/account', className }: UserMenuProps) {
  const { t } = useTranslation();
  return (
    <Dropdown.Root>
      <Dropdown.Trigger asChild>
        <button
          type='button'
          className={cn(
            'touch-target relative flex items-center gap-2 rounded-lg p-1 pe-2 text-start',
            'transition-colors duration-200 ease-out hover:bg-bg-weak-50 data-[state=open]:bg-bg-weak-50',
            className,
          )}
        >
          <Initial name={name} />
          {/* Below md the name and role are read out only; the menu shows them when opened. */}
          <span className='flex min-w-0 flex-col max-md:sr-only'>
            <bdi className='truncate text-label-sm text-text-strong-950'>{name}</bdi>
            {role && <span className='truncate text-paragraph-xs text-text-sub-600'>{role}</span>}
          </span>
          <RiArrowDownSLine className='size-5 shrink-0 text-text-soft-400 max-md:hidden' aria-hidden />
        </button>
      </Dropdown.Trigger>
      <Dropdown.Content align='end' className='w-64'>
        <div className='flex items-center gap-3 p-2'>
          <Initial name={name} />
          <div className='flex min-w-0 flex-col'>
            <bdi className='truncate text-label-sm text-text-strong-950'>{name}</bdi>
            {role && <span className='truncate text-paragraph-xs text-text-sub-600'>{role}</span>}
          </div>
        </div>
        <Dropdown.Separator className='h-px bg-stroke-soft-200' />
        <Dropdown.Item asChild>
          <Link to={accountTo}>
            <Dropdown.ItemIcon as={RiUserLine} />
            {t('shell.userMenu.account')}
          </Link>
        </Dropdown.Item>
        <Dropdown.Item onSelect={onSignOut}>
          <Dropdown.ItemIcon as={RiLogoutBoxRLine} className='mirror-rtl' />
          {t('shell.userMenu.signOut')}
        </Dropdown.Item>
      </Dropdown.Content>
    </Dropdown.Root>
  );
}

/** The round initial and two lines of text, while `GET /api/v1/me` loads. */
export function UserMenuSkeleton({ className }: { className?: string }) {
  const { t } = useTranslation();
  return (
    <div className={cn('flex items-center gap-2 p-1 pe-2', className)} data-testid='user-menu-skeleton' aria-busy='true'>
      <span className='sr-only'>{t('shell.loading')}</span>
      <div className='size-8 rounded-full bg-bg-soft-200' aria-hidden />
      <div className='flex flex-col gap-1.5 max-md:hidden' aria-hidden>
        <div className='h-3 w-24 rounded-md bg-bg-soft-200' />
        <div className='h-2.5 w-14 rounded-md bg-bg-soft-200' />
      </div>
    </div>
  );
}
