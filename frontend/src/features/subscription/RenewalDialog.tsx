import { zodResolver } from '@hookform/resolvers/zod';
import type { TFunction } from 'i18next';
import { Controller, useForm } from 'react-hook-form';
import { useTranslation } from 'react-i18next';
import { z } from 'zod';
import { FormDialog } from '@/components/shared/form-dialog';
import { FormField } from '@/components/shared/form-field';
import { toast } from '@/components/shared/toast';
import * as Select from '@/components/ui/select';
import * as Textarea from '@/components/ui/textarea';
import { FailureAlert } from '@/features/auth/failure';
import { ApiError } from '@/lib/api';
import { useRenewalRequest, type BillingCycle, type Plan } from './api';

// The request dialog of S5-01 (part 1.6) on the shared FormDialog: the plan, the cycle and a message,
// then "إرسال الطلب". The plan and cycle open on the current ones (decision 108 accepts the current plan
// even once switched off); the message is up to 1,000 characters, sent in the email and never stored.
// Ctrl+Enter sends from the message, where Enter is a new line (part 7). A fourth request in a day is
// refused with 429 and says when the next one can go.

const FIELDS = ['plan_id', 'billing_cycle', 'message'] as const;
const FORM_ID = 'renewal-form';
const CYCLES: BillingCycle[] = ['monthly', 'yearly'];

const schema = (t: TFunction) =>
  z.object({
    plan_id: z.string().min(1, t('subscription.request.planRequired')).transform(Number),
    billing_cycle: z.enum(CYCLES),
    message: z.string().max(1000, t('subscription.request.messageLong')),
  });

type RenewalForm = z.input<ReturnType<typeof schema>>;
type RenewalOutput = z.output<ReturnType<typeof schema>>;

/** The 429 says when the next request can go, in whole hours from `Retry-After`; any other refusal as every form says it. */
function Failure({ error }: { error: unknown }) {
  const { t } = useTranslation();
  // Without `Retry-After` (a proxy's 429) no wait is made up: the refusal as every form says it.
  if (error instanceof ApiError && error.code === 'too_many_attempts' && error.retryAfter) {
    return <FailureAlert error={error}>{t('subscription.request.tooMany', { count: Math.max(1, Math.ceil(error.retryAfter / 3600)) })}</FailureAlert>;
  }
  return <FailureAlert error={error} />;
}

export function RenewalDialog({ plans, current, onClose }: { plans: Plan[]; current: { plan: Plan; billing_cycle: BillingCycle | null } | null; onClose: () => void }) {
  const { t } = useTranslation();
  const save = useRenewalRequest();
  // The current plan stays a choice when the platform owner has switched it off.
  const choices = current && !plans.some((p) => p.id === current.plan.id) ? [current.plan, ...plans] : plans;
  const form = useForm<RenewalForm, unknown, RenewalOutput>({
    resolver: zodResolver(schema(t)),
    defaultValues: { plan_id: String(current?.plan.id ?? choices[0]?.id ?? ''), billing_cycle: current?.billing_cycle ?? 'monthly', message: '' },
  });

  const choice = (name: 'plan_id' | 'billing_cycle', options: [string, string][]) => (
    <FormField name={name} label={t(`subscription.request.${name}`)} required>
      {({ id, 'aria-describedby': describedBy, 'aria-invalid': ariaInvalid }) => (
        <Controller
          name={name}
          control={form.control}
          render={({ field }) => (
            <Select.Root value={field.value} onValueChange={field.onChange} hasError={ariaInvalid}>
              <Select.Trigger ref={field.ref} id={id} aria-describedby={describedBy} aria-invalid={ariaInvalid} onBlur={field.onBlur}>
                <Select.Value />
              </Select.Trigger>
              <Select.Content>
                {options.map(([value, label]) => (
                  <Select.Item key={value} value={value}>
                    {label}
                  </Select.Item>
                ))}
              </Select.Content>
            </Select.Root>
          )}
        />
      )}
    </FormField>
  );

  return (
    <FormDialog
      title={t('subscription.request.title')}
      id={FORM_ID}
      form={form}
      fields={FIELDS}
      save={save}
      onSaved={() => toast.show({ message: t('subscription.request.sent') })}
      onClose={onClose}
      returnFocus={() => document.querySelector<HTMLElement>('#content h1')}
      failure={Failure}
      submit={{ label: t('subscription.request.send'), busy: t('subscription.request.sending') }}
    >
      {choice(
        'plan_id',
        choices.map((p) => [String(p.id), p.name_ar]),
      )}
      {choice(
        'billing_cycle',
        CYCLES.map((c) => [c, t(`subscription.cycle.${c}`)]),
      )}
      <FormField name='message' label={t('subscription.request.message')} hint={t('subscription.request.messageHint')}>
        {(props) => (
          <Textarea.Root
            simple
            {...props}
            {...form.register('message')}
            rows={4}
            maxLength={1000}
            hasError={props['aria-invalid']}
            onKeyDown={(event) => {
              if (event.key === 'Enter' && (event.ctrlKey || event.metaKey)) {
                event.preventDefault();
                event.currentTarget.form?.requestSubmit();
              }
            }}
          />
        )}
      </FormField>
    </FormDialog>
  );
}
