import type { RemixiconComponentType } from '@remixicon/react';
import { useEffect, useId, useRef, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import * as Button from '@/components/ui/button';
import { cn } from '@/utils/cn';

// StateBlock (conventions C6, ui-prompts UI-4): the loading, empty and error states every screen
// shows in place of its data. One of the 14 shared components; the error pages of S1-14 sit on it.

export type SkeletonShape = 'list' | 'table' | 'form' | 'document' | 'report' | 'tree' | 'cards';

export type StateBlockProps =
  | { state: 'loading'; shape: SkeletonShape }
  | { state: 'empty'; text: string; action?: ReactNode }
  | {
      state: 'error';
      message: string;
      /** "إعادة المحاولة" runs it; it comes first, as the main button. */
      onRetry?: () => void;
      /** The retry is busy while the request runs again. */
      retrying?: boolean;
      /** Given when the block replaces the whole page (S1-14): the page's heading. */
      title?: string;
      icon?: RemixiconComponentType;
      /** The error's code, small, for support. */
      code?: string;
      /** More buttons after the retry, main button first. */
      actions?: ReactNode;
      /** Moves focus to the heading when it shows, so a screen reader reads it first. */
      focusTitle?: boolean;
    };

const bar = 'rounded-md bg-bg-soft-200';

function Rows({ count, className }: { count: number; className?: string }) {
  return (
    <div className='flex flex-col divide-y divide-stroke-soft-200'>
      {Array.from({ length: count }, (_, row) => (
        <div key={row} className='flex h-11 items-center gap-6 px-3'>
          <div className={cn(bar, 'h-3 w-20', className)} />
          <div className={cn(bar, 'h-3 flex-1')} />
          <div className={cn(bar, 'h-3 w-24')} />
        </div>
      ))}
    </div>
  );
}

function Fields({ count }: { count: number }) {
  return (
    <div className='flex flex-col gap-5'>
      {Array.from({ length: count }, (_, field) => (
        <div key={field} className='flex flex-col gap-2'>
          <div className={cn(bar, 'h-3 w-24')} />
          <div className={cn(bar, 'h-10 w-full')} />
        </div>
      ))}
    </div>
  );
}

const skeletons: Record<SkeletonShape, () => ReactNode> = {
  list: () => (
    <>
      <div className={cn(bar, 'h-9 w-full max-w-sm')} />
      <Rows count={8} />
    </>
  ),
  // A table with no search or filter above it (S1-10).
  table: () => <Rows count={8} />,
  report: () => (
    <>
      <div className={cn(bar, 'h-9 w-full max-w-lg')} />
      <Rows count={6} />
      <div className='border-t-[3px] border-double border-stroke-sub-300 px-3 pt-3'>
        <div className={cn(bar, 'h-3 w-32')} />
      </div>
    </>
  ),
  form: () => (
    <div className='w-full max-w-xl'>
      <Fields count={4} />
    </div>
  ),
  document: () => (
    <>
      <div className='grid gap-5 sm:grid-cols-2'>
        <Fields count={2} />
        <Fields count={2} />
      </div>
      <Rows count={3} />
      <div className={cn(bar, 'ms-auto h-16 w-full max-w-xs')} />
    </>
  ),
  tree: () => (
    <div className='flex flex-col'>
      {[0, 1, 2, 2, 1, 2, 0, 1].map((depth, row) => (
        <div key={row} className='flex h-11 items-center gap-3 px-3'>
          <div className={cn(bar, 'h-3 w-16', depth === 1 && 'ms-6', depth === 2 && 'ms-12')} />
          <div className={cn(bar, 'h-3 w-40')} />
        </div>
      ))}
    </div>
  ),
  cards: () => (
    <div className='grid gap-4 sm:grid-cols-2 xl:grid-cols-4'>
      {Array.from({ length: 4 }, (_, card) => (
        <div key={card} className='flex flex-col gap-3 rounded-xl p-4 ring-1 ring-stroke-soft-200 ring-inset'>
          <div className={cn(bar, 'h-3 w-20')} />
          <div className={cn(bar, 'h-6 w-28')} />
        </div>
      ))}
    </div>
  ),
};

function ErrorBlock({ message, onRetry, retrying = false, title, icon: Icon, code, actions, focusTitle = false }: Extract<StateBlockProps, { state: 'error' }>) {
  const { t } = useTranslation();
  const heading = useRef<HTMLHeadingElement>(null);
  const headingId = useId();
  useEffect(() => {
    if (focusTitle) heading.current?.focus();
  }, [focusTitle, title]);

  return (
    // A page-replacing block is a section named by its heading; an inline one is announced as an alert.
    <section
      role={title ? undefined : 'alert'}
      aria-labelledby={title ? headingId : undefined}
      className='mx-auto flex w-full max-w-md flex-col items-center gap-3 py-12 text-center sm:py-16'
    >
      {Icon && <Icon className='size-6 text-text-soft-400' aria-hidden />}
      {title && (
        <h1 id={headingId} ref={heading} tabIndex={-1} className='text-title-h6 text-balance text-text-strong-950 outline-none'>
          {title}
        </h1>
      )}
      <p className='text-paragraph-sm text-pretty text-text-sub-600'>{message}</p>
      {code && (
        <p className='text-paragraph-xs text-text-soft-400'>
          {t('state.code')}{' '}
          <bdi dir='ltr' className='font-mono'>
            {code}
          </bdi>
        </p>
      )}
      {(onRetry !== undefined || actions !== undefined) && (
        // On a phone the buttons take the full width and stack, main button first.
        <div className='mt-3 flex w-full flex-col gap-2 *:w-full sm:w-auto sm:flex-row sm:justify-center sm:*:w-auto'>
          {onRetry && (
            <Button.Root variant='primary' mode='filled' size='medium' onClick={onRetry} disabled={retrying} aria-busy={retrying}>
              {t('state.retry')}
            </Button.Root>
          )}
          {actions}
        </div>
      )}
    </section>
  );
}

export function StateBlock(props: StateBlockProps) {
  const { t } = useTranslation();
  if (props.state === 'loading') {
    return (
      <div data-testid='state-loading' data-shape={props.shape} aria-busy='true' className='flex w-full flex-col gap-4'>
        <span className='sr-only'>{t('state.loading')}</span>
        <div className='contents' aria-hidden>
          {skeletons[props.shape]()}
        </div>
      </div>
    );
  }
  if (props.state === 'empty') {
    return (
      <div className='mx-auto flex w-full max-w-md flex-col items-center gap-4 py-12 text-center'>
        <p className='text-paragraph-sm text-pretty text-text-sub-600'>{props.text}</p>
        {props.action}
      </div>
    );
  }
  return <ErrorBlock {...props} />;
}
