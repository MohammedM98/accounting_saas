// AlignUI Datepicker v0.0.0

import * as React from 'react';
import { useDirection } from '@radix-ui/react-direction';
import { RiArrowLeftSLine, RiArrowRightSLine } from '@remixicon/react';
import { DayPicker } from 'react-day-picker';

import { compactButtonVariants } from '@/components/ui/compact-button';
import { cn } from '@/utils/cn';

export type CalendarProps = React.ComponentProps<typeof DayPicker>;

// react-day-picker v9 (v8, which the starter used, does not run on React 19): the same look, with the
// v9 class names. A day's state (selected, range, outside) now sits on the cell, not on its button.
function Calendar({
  classNames,
  showOutsideDays = true,
  ...rest
}: CalendarProps) {
  const dir = useDirection();
  const navButton = compactButtonVariants({
    variant: 'white',
    size: 'large',
  }).root({ class: 'pointer-events-auto' });

  return (
    <DayPicker
      dir={dir}
      showOutsideDays={showOutsideDays}
      classNames={{
        root: 'relative',
        // v9 puts the nav inside `months`, so the line goes between two months, not after every child
        months: 'flex',
        month:
          'space-y-2 p-5 [&+&]:border-s [&+&]:border-stroke-soft-200',
        month_caption:
          'flex justify-center items-center rounded-lg bg-bg-weak-50 h-9',
        caption_label: 'text-label-sm text-text-sub-600 select-none',
        nav: 'pointer-events-none absolute inset-x-5 top-5 z-10 flex h-9 items-center justify-between px-1.5',
        button_previous: navButton,
        button_next: navButton,
        month_grid: 'w-full border-collapse',
        weekdays: 'flex gap-2',
        weekday:
          'text-text-soft-400 text-label-sm size-10 flex items-center justify-center text-center select-none',
        week: 'grid grid-flow-col auto-cols-auto w-full mt-2 gap-2',
        day: 'group/cell relative size-10 shrink-0 select-none p-0',
        day_button: cn(
          // base
          'touch-target relative flex size-10 shrink-0 items-center justify-center rounded-lg text-center text-label-sm text-text-sub-600 outline-hidden',
          'transition duration-200 ease-out',
          // hover
          'hover:bg-bg-weak-50 hover:text-text-strong-950',
          // focus visible
          'focus:outline-hidden focus-visible:bg-bg-weak-50 focus-visible:text-text-strong-950',
        ),
        selected:
          'day-selected [&>button]:bg-primary-base [&>button]:text-static-white',
        // a range's cells share one band; `before` bridges the gap to the next cell (the end side)
        range_start: cn(
          'day-range-start rounded-s-lg bg-primary-alpha-10',
          'before:absolute before:inset-y-0 before:-end-2 before:w-2 before:bg-primary-alpha-10 last:before:hidden',
        ),
        range_middle: cn(
          'day-range-middle bg-primary-alpha-10 first:rounded-s-lg last:rounded-e-lg [&>button]:bg-transparent! [&>button]:text-primary-base!',
          'before:absolute before:inset-y-0 before:-end-2 before:w-2 before:bg-primary-alpha-10 last:before:hidden',
        ),
        range_end: 'day-range-end rounded-e-lg bg-primary-alpha-10 before:hidden!',
        today: 'day-today',
        outside:
          'day-outside [&:not([aria-selected=true])>button]:text-text-disabled-300',
        disabled: 'day-disabled [&>button]:text-text-disabled-300!',
        hidden: 'invisible',
        ...classNames,
      }}
      components={{
        // Previous and next point the way the calendar reads: mirrored right to left.
        Chevron: ({ orientation, className, disabled }) => {
          const Icon =
            orientation === 'left' ? RiArrowLeftSLine : RiArrowRightSLine;
          return (
            <Icon
              className={cn(
                'mirror-rtl size-5',
                disabled && 'opacity-50',
                className,
              )}
            />
          );
        },
      }}
      {...rest}
    />
  );
}

export { Calendar };
