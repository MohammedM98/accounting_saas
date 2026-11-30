import { RiArrowRightLine } from '@remixicon/react';
import type { ComponentType, ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import * as Button from '@/components/ui/button';
import * as LinkButton from '@/components/ui/link-button';
import { cn } from '@/utils/cn';
import { DevFrame } from '../foundations/frame';

// The pieces of the flow wireframes (PK-00-P4-11): a flow is its steps in the order of plan B11,
// each the screen code it stands for and the page drawn from a foundation. The bar above each page
// names the flow, marks the current step with aria-current="step" and links to every step.

export type FlowKey = 'f1' | 'f2' | 'f3' | 'f4' | 'f5' | 'f6';

/** What a step's page gets: the address of another step of its flow, by its slug. */
export type StepProps = { to: (slug: string) => string };

export type FlowStep = {
  slug: string;
  /** The screen the page stands for (docs/screens.md). */
  code: string;
  Page: ComponentType<StepProps>;
  /** A public page (AuthPage), drawn without the shell. */
  plain?: boolean;
};

export function FlowBar({ flow, steps, current }: { flow: FlowKey; steps: FlowStep[]; current: FlowStep }) {
  const { t } = useTranslation();
  const name = t(`dev.flows.names.${flow}`);
  return (
    <nav aria-label={t('dev.flows.bar', { code: flow.toUpperCase(), name })} className='mb-5 flex flex-col gap-3 border-b border-dashed border-stroke-sub-300 pb-4'>
      <p className='text-paragraph-xs text-text-soft-400'>{t('dev.flows.note')}</p>
      <ol className='flex flex-wrap gap-1.5'>
        {steps.map((step, index) => {
          const here = step === current;
          return (
            <li key={step.slug}>
              <Link
                to={`/dev/flows/${flow}/${step.slug}`}
                aria-current={here ? 'step' : undefined}
                className={cn(
                  'flex min-h-11 items-center gap-1.5 rounded-lg px-2.5 sm:min-h-9 text-paragraph-xs text-text-sub-600 ring-1 ring-stroke-soft-200 ring-inset hover:bg-bg-weak-50 focus-visible:outline-2 focus-visible:outline-primary-base',
                  here && 'bg-bg-white-0 text-label-xs text-text-strong-950 shadow-regular-xs ring-primary-base',
                )}
              >
                <span className='num text-text-soft-400'>{index + 1}</span>
                <span dir='ltr' className='num whitespace-nowrap'>
                  {step.code}
                </span>
                {/* On a phone only the current step keeps its name in sight, so the bar stays short. */}
                <span className={cn(!here && 'max-sm:sr-only')}>{t(`dev.flows.steps.${flow}.${step.slug}`)}</span>
              </Link>
            </li>
          );
        })}
      </ol>
      <p className='text-paragraph-sm text-text-sub-600'>
        <span dir='ltr' className='num'>
          {flow.toUpperCase()}
        </span>{' '}
        {name} · {t('dev.flows.screen')}{' '}
        <span dir='ltr' className='num whitespace-nowrap text-text-strong-950'>
          {current.code}
        </span>{' '}
        {t(`dev.flows.screens.${current.code}`)}
      </p>
    </nav>
  );
}

/** A flow page inside the shell's frame, or on the page ground for a public page. */
export function FlowFrame({ plain, bar, children }: { plain?: boolean; bar: ReactNode; children: ReactNode }) {
  if (plain) {
    return (
      <>
        <div className='bg-bg-weak-50 px-4 pt-4'>{bar}</div>
        {children}
      </>
    );
  }
  return (
    <DevFrame>
      {bar}
      {children}
    </DevFrame>
  );
}

/** The page's one main action, which opens the next step. */
export function NextButton({ to, children, size = 'small', className }: { to: string; children: ReactNode; size?: 'small' | 'medium' | 'xsmall'; className?: string }) {
  return (
    <Button.Root asChild variant='primary' mode='filled' size={size} className={className}>
      <Link to={to}>{children}</Link>
    </Button.Root>
  );
}

/** Any other action that opens a step: outlined, as every action but the main one. */
export function StepButton({ to, children, size = 'small' }: { to: string; children: ReactNode; size?: 'small' | 'xsmall' }) {
  return (
    <Button.Root asChild variant='neutral' mode='stroke' size={size}>
      <Link to={to}>{children}</Link>
    </Button.Root>
  );
}

/** "الخطوة التالية: …" at the foot of an F2 page. */
export function NextStepLink({ to, children }: { to: string; children: ReactNode }) {
  return (
    <LinkButton.Root asChild variant='primary' size='medium'>
      <Link to={to}>
        {children}
        <LinkButton.Icon as={RiArrowRightLine} className='mirror-rtl' />
      </Link>
    </LinkButton.Root>
  );
}

/** A code or amount put into an Arabic sentence by a translation, kept left to right (LRI … PDI). */
export const ltr = (value: string | null) => `⁦${value ?? ''}⁩`;
