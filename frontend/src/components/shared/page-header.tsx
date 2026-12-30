import { RiMore2Fill, type RemixiconComponentType } from '@remixicon/react';
import { useEffect, useRef, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { DocText } from '@/components/shared/doc-text';
import * as Button from '@/components/ui/button';
import * as Dropdown from '@/components/ui/dropdown';

// PageHeader (conventions C6, ui-prompts UI-4): the page's title as its h1, an optional line under
// it, the state and the unsaved mark beside it, then the actions at the end with one main action
// at most, last and solid; the rest outlined, and the rarer ones behind "المزيد". One of the 14
// shared components. A form foundation that keeps its own main action (FormPage, DocumentFormPage)
// is given a header with the title and state only.

export type HeaderAction = {
  label: string;
  icon?: RemixiconComponentType;
  /** A link to another page, or a button. */
  href?: string;
  /** The history state the link opens its page with. */
  state?: unknown;
  onClick?: () => void;
  disabled?: boolean;
  /** "حذف" and the like, in the menu only. */
  tone?: 'error';
};

export type PageHeaderProps = {
  title: string;
  line?: ReactNode;
  /** A `StatusBadge`. */
  status?: ReactNode;
  /** Shows "تغييرات غير محفوظة" beside the title. */
  unsaved?: boolean;
  /** The one main action of the page. */
  mainAction?: HeaderAction;
  actions?: HeaderAction[];
  /** Behind "المزيد". */
  menu?: HeaderAction[];
  /**
   * The title takes the focus once, when the page opens, so a screen reader starts there. A form
   * whose first field takes the focus (sign-in, document forms) passes false.
   */
  autoFocus?: boolean;
};

function ActionButton({ action, main }: { action: HeaderAction; main: boolean }) {
  const look = main ? ({ variant: 'primary', mode: 'filled' } as const) : ({ variant: 'neutral', mode: 'stroke' } as const);
  const content = (
    <>
      {action.icon && <Button.Icon as={action.icon} />}
      {action.label}
    </>
  );
  if (action.href && !action.disabled) {
    return (
      <Button.Root {...look} size='small' asChild>
        <Link to={action.href} state={action.state}>
          {content}
        </Link>
      </Button.Root>
    );
  }
  return (
    <Button.Root {...look} size='small' onClick={action.onClick} disabled={action.disabled}>
      {content}
    </Button.Root>
  );
}

/** The rarer actions behind "المزيد"; "حذف" and the like in red. A document form puts it among its actions. */
export function HeaderMenu({ menu }: { menu: HeaderAction[] }) {
  const { t } = useTranslation();
  if (menu.length === 0) return null;
  return (
    <Dropdown.Root>
      <Dropdown.Trigger asChild>
        <Button.Root variant='neutral' mode='stroke' size='small' aria-label={t('header.more')}>
          <Button.Icon as={RiMore2Fill} />
        </Button.Root>
      </Dropdown.Trigger>
      <Dropdown.Content align='end' className='w-56'>
        {menu.map((item, index) => (
          <Dropdown.Item
            key={index}
            disabled={item.disabled}
            onSelect={item.onClick}
            asChild={Boolean(item.href && !item.disabled)}
            className={item.tone === 'error' ? 'text-error-base' : undefined}
          >
            {item.href && !item.disabled ? (
              <Link to={item.href}>
                {item.icon && <Dropdown.ItemIcon as={item.icon} className={item.tone === 'error' ? 'text-error-base' : undefined} />}
                {item.label}
              </Link>
            ) : (
              <>
                {item.icon && <Dropdown.ItemIcon as={item.icon} className={item.tone === 'error' ? 'text-error-base' : undefined} />}
                {item.label}
              </>
            )}
          </Dropdown.Item>
        ))}
      </Dropdown.Content>
    </Dropdown.Root>
  );
}

export function PageHeader({ title, line, status, unsaved = false, mainAction, actions = [], menu = [], autoFocus = true }: PageHeaderProps) {
  const { t } = useTranslation();
  const heading = useRef<HTMLHeadingElement>(null);
  // Once per page: a title that changes later (a number given on save) leaves the focus where it is.
  const focusOnOpen = useRef(autoFocus);
  useEffect(() => {
    if (focusOnOpen.current) heading.current?.focus({ preventScroll: true });
  }, []);

  return (
    <header className='flex flex-wrap items-center justify-between gap-3'>
      <div className='flex min-w-0 flex-col gap-1'>
        <div className='flex flex-wrap items-center gap-x-3 gap-y-1'>
          <h1 ref={heading} tabIndex={-1} className='text-title-h6 text-balance text-text-strong-950 outline-none'>
            {/* A title can be a name the user typed (S1 section 1.2). */}
            <bdi>
              <DocText>{title}</DocText>
            </bdi>
          </h1>
          {status}
          {unsaved && <span className='text-paragraph-xs text-text-sub-600'>{t('header.unsaved')}</span>}
        </div>
        {line && <p className='text-paragraph-sm text-pretty text-text-sub-600'>{line}</p>}
      </div>
      {(mainAction || actions.length > 0 || menu.length > 0) && (
        <div className='flex flex-wrap items-center gap-2 print:hidden'>
          <HeaderMenu menu={menu} />
          {actions.map((action, index) => (
            <ActionButton key={index} action={action} main={false} />
          ))}
          {mainAction && (
            <div data-main-action className='contents'>
              <ActionButton action={mainAction} main />
            </div>
          )}
        </div>
      )}
    </header>
  );
}
