import { RiCalendarLine } from '@remixicon/react';
import { useMemo, useRef, useState, type ChangeEvent, type ComponentProps, type FocusEvent } from 'react';
import mergeRefs from 'merge-refs';
import { useTranslation } from 'react-i18next';
import { ar } from 'react-day-picker/locale';
import * as CompactButton from '@/components/ui/compact-button';
import { Calendar } from '@/components/ui/datepicker';
import * as Input from '@/components/ui/input';
import * as Popover from '@/components/ui/popover';
import { formatDate } from '@/lib/date';
import { westernDigits } from '@/lib/digits';

// DateInput (conventions C1, ui-prompts UI-4): shows and takes `dd/mm/yyyy`, gives `YYYY-MM-DD`. Typing
// works without the calendar; a typed day that does not exist, or one half typed, gives "" and the
// text stays for the user to finish. The calendar beside it has the Levantine month names and weeks
// from Saturday. One of the 14 shared components.

export type DateInputProps = Omit<ComponentProps<'input'>, 'value' | 'onChange' | 'size' | 'type' | 'className'> & {
  /** `YYYY-MM-DD`, "" when empty. */
  value: string;
  onChange: (value: string) => void;
  /**
   * Gives a text that is no date as it was typed, not "": the form of an optional date refuses it, where
   * "" would save the document without the date the user believes is there.
   */
  keepTyped?: boolean;
  size?: 'medium' | 'small' | 'xsmall';
};

const ISO = /^(\d{4})-(\d{2})-(\d{2})$/;
const TYPED = /^(\d{1,2})\/(\d{1,2})\/([1-9]\d{3})$/;

/** The date as the field writes it; a text that is no date is shown only where the field keeps one (`keepTyped`). */
const show = (value: string, kept = false) => (ISO.test(value) ? formatDate(value) : kept ? value : '');
const two = (n: number) => String(n).padStart(2, '0');
const iso = (date: Date) => `${date.getFullYear()}-${two(date.getMonth() + 1)}-${two(date.getDate())}`;

/** `1/3/2026` → `2026-03-01`; "" when it is not a day of the calendar. */
function parse(text: string): string {
  const m = TYPED.exec(text);
  if (!m) return '';
  const [day, month, year] = [Number(m[1]), Number(m[2]), Number(m[3])];
  // A local date, so no time zone moves the day; a day past the month's end rolls over and is refused.
  const date = new Date(year, month - 1, day);
  return date.getFullYear() === year && date.getMonth() === month - 1 && date.getDate() === day ? iso(date) : '';
}

/** A local date for the calendar, from `YYYY-MM-DD`. */
function toDate(value: string): Date | undefined {
  const m = ISO.exec(value);
  return m ? new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3])) : undefined;
}

export function DateInput({ value, onChange, keepTyped = false, size, onBlur, disabled, readOnly, ref, ...rest }: DateInputProps) {
  const { t } = useTranslation();
  const input = useRef<HTMLInputElement>(null);
  const [open, setOpen] = useState(false);
  // The text as typed; set again from `value` whenever the form changes it from outside.
  const [text, setText] = useState(() => show(value, keepTyped));
  // `sent` is the last date this field gave: when the form's value catches up with it (a router's
  // address can take a render), the text being typed is kept.
  const [given, setGiven] = useState(value);
  const [sent, setSent] = useState(value);
  if (value !== given) {
    setGiven(value);
    if (value !== sent) {
      setSent(value);
      setText(show(value, keepTyped));
    }
  }

  // The Arabic locale with the Levantine month names (owner's decision 29), in the caption and in every label.
  const locale = useMemo(() => {
    const months = t('date.months', { returnObjects: true }) as string[];
    return { ...ar, localize: { ...ar.localize, month: (index: number) => months[index]! } };
  }, [t]);

  const give = (next: string) => {
    setSent(next);
    if (next !== value) onChange(next);
  };
  const change = (event: ChangeEvent<HTMLInputElement>) => {
    const typed = westernDigits(event.target.value);
    setText(typed);
    give(parse(typed) || (keepTyped ? typed.trim() : ''));
  };
  // A finished date is written out in full: 1/3/2026 becomes 01/03/2026.
  const blur = (event: FocusEvent<HTMLInputElement>) => {
    if (ISO.test(value)) setText(show(value));
    onBlur?.(event);
  };
  const pick = (date: Date | undefined) => {
    if (!date) return;
    give(iso(date));
    setText(show(iso(date)));
    setOpen(false);
    input.current?.focus();
  };

  const selected = toDate(value);
  return (
    <Popover.Root open={open} onOpenChange={setOpen}>
      <Popover.Anchor asChild>
        <Input.Root dir='ltr' size={size} hasError={rest['aria-invalid'] === true || rest['aria-invalid'] === 'true'}>
          <Input.Wrapper>
            <Input.Input
              autoComplete='off'
              placeholder={t('date.placeholder')}
              {...rest}
              ref={mergeRefs(input, ref)}
              type='text'
              inputMode='numeric'
              disabled={disabled}
              readOnly={readOnly}
              value={text}
              onChange={change}
              onBlur={blur}
              className='num text-end'
            />
            {/* After the date for Tab, as the Arabic line reads; drawn at the field's left edge, the line's end. */}
            {!disabled && !readOnly && (
              <Popover.Trigger asChild>
                <CompactButton.Root variant='ghost' className='order-first' aria-label={t('date.open')}>
                  <CompactButton.Icon as={RiCalendarLine} />
                </CompactButton.Root>
              </Popover.Trigger>
            )}
          </Input.Wrapper>
        </Input.Root>
      </Popover.Anchor>
      <Popover.Content align='end' showArrow={false} className='p-0'>
        <Calendar autoFocus mode='single' locale={locale} weekStartsOn={6} selected={selected} defaultMonth={selected} onSelect={pick} />
      </Popover.Content>
    </Popover.Root>
  );
}
