import { zodResolver } from '@hookform/resolvers/zod';
import { RiDownloadLine, RiFileCopyLine } from '@remixicon/react';
import { useQueryClient } from '@tanstack/react-query';
import { useEffect, useState, type FormEvent } from 'react';
import { FormProvider, useForm, type UseFormReturn } from 'react-hook-form';
import { useTranslation } from 'react-i18next';
import { useNavigate } from 'react-router';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { FormField } from '@/components/shared/form-field';
import { FormSection } from '@/components/shared/layout/form-page';
import { toast } from '@/components/shared/toast';
import * as Button from '@/components/ui/button';
import * as CompactButton from '@/components/ui/compact-button';
import * as Input from '@/components/ui/input';
import * as Label from '@/components/ui/label';
import { ApiError } from '@/lib/api';
import { formatMoment } from '@/lib/date';
import { meQueryKey, type Me } from '@/lib/permissions';
import { FailureAlert, minutes } from '../auth/failure';
import { useConfirmTwoFactor, useNewRecoveryCodes, useStartTwoFactor, useTurnOffTwoFactor, type TwoFactorSetup } from './api';
import { codeSchema, currentPasswordSchema, type CodeForm, type CodeValues, type CurrentPasswordValues } from './schema';
import type { TabParts } from './Page';

// The two-factor tab of S1-07. Off: a short text, the current password and "تفعيل التحقق الثنائي"
// (decision 55); then the QR code, the setup key, the code and "تأكيد". On: the date it was turned on
// (decision 58), the current password, "إنشاء رموز استرداد جديدة" and "إيقاف التحقق الثنائي" after a
// ConfirmDialog (hidden when the company requires two-factor). The recovery codes show once, after
// confirming or regenerating, with "نسخ" and "تنزيل"; they live in this page only, so a reload never
// shows them again. A wrong password counts toward the lock (decision 54). Everything stays in a
// read-only company (V-33, owner's decision 3).

type Field = 'current_password' | 'code';

export function useTwoFactorTab(me: Me): TabParts {
  const { t } = useTranslation();
  const navigate = useNavigate();
  const queryClient = useQueryClient();
  const start = useStartTwoFactor();
  const confirm = useConfirmTwoFactor();
  const newCodes = useNewRecoveryCodes();
  const turnOff = useTurnOffTwoFactor();
  const passwordForm = useForm<CurrentPasswordValues>({ resolver: zodResolver(currentPasswordSchema(t)), defaultValues: { current_password: '' } });
  const codeForm = useForm<CodeForm, unknown, CodeValues>({ resolver: zodResolver(codeSchema(t)), defaultValues: { code: '' } });
  const [setup, setSetup] = useState<TwoFactorSetup | null>(null);
  const [codes, setCodes] = useState<string[] | null>(null);
  const [asking, setAsking] = useState(false);
  const [failure, setFailure] = useState<unknown>(null);
  const busy = start.isPending || confirm.isPending || newCodes.isPending;

  const enabled = me.user.two_factor_enabled;
  // A company that requires two-factor: `GET /api/v1/me` is read again only after the codes were seen,
  // because the new answer moves the shell to the whole app and this page would be drawn again without them.
  const waiting = codes !== null && !enabled;
  const held = waiting && me.require_two_factor;
  const mode = enabled ? 'on' : setup ? 'setup' : 'off';

  // The refused field takes focus once the fieldset is enabled again (or once it is drawn).
  const [focusNext, setFocusNext] = useState<Field | null>(null);
  useEffect(() => {
    if (busy || !focusNext) return;
    if (focusNext === 'code') codeForm.setFocus('code');
    else passwordForm.setFocus('current_password');
  }, [busy, focusNext, codeForm, passwordForm]);

  /** A 422 on the field is shown beside it, which is cleared and takes focus; anything else is at the top. */
  const refused = (name: Field) => (error: unknown) => {
    const said = error instanceof ApiError && error.status === 422 ? error.errors[name]?.[0] : undefined;
    if (!said) {
      setFailure(error);
      return;
    }
    const form = (name === 'code' ? codeForm : passwordForm) as unknown as UseFormReturn<Record<Field, string>>;
    form.resetField(name, { defaultValue: '' });
    form.setError(name, { type: 'server', message: said });
    setFocusNext(name);
  };

  const showCodes = (list: string[]) => {
    setCodes(list);
    passwordForm.reset({ current_password: '' });
  };

  const submit = (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    setFailure(null);
    setFocusNext(null);
    if (held) {
      void queryClient.invalidateQueries({ queryKey: meQueryKey }).then(() => navigate('/'));
      return;
    }
    if (mode === 'setup') {
      void codeForm.handleSubmit(({ code }) =>
        confirm.mutate(code, {
          onSuccess: ({ data }) => {
            setSetup(null);
            codeForm.reset({ code: '' });
            setCodes(data.recovery_codes);
            toast.show({ message: t('account.twoFactor.turnedOn') });
            if (!me.require_two_factor) void queryClient.invalidateQueries({ queryKey: meQueryKey });
          },
          onError: refused('code'),
        }),
      )(event);
      return;
    }
    void passwordForm.handleSubmit(({ current_password }) => {
      if (mode === 'off') {
        start.mutate(current_password, {
          onSuccess: ({ data }) => {
            setSetup(data);
            passwordForm.reset({ current_password: '' });
            setFocusNext('code');
          },
          onError: refused('current_password'),
        });
      } else {
        newCodes.mutate(current_password, {
          onSuccess: ({ data }) => {
            showCodes(data.recovery_codes);
            toast.show({ message: t('account.twoFactor.created') });
          },
          onError: refused('current_password'),
        });
      }
    })(event);
  };

  const askTurnOff = () => {
    setFailure(null);
    void passwordForm.handleSubmit(() => setAsking(true))();
  };

  const copy = (text: string, done: string) => {
    const failed = () => toast.show({ message: t('account.twoFactor.copyFailed'), tone: 'warning' });
    if (!navigator.clipboard) return failed();
    navigator.clipboard.writeText(text).then(() => toast.show({ message: done }), failed);
  };

  const download = (list: string[]) => {
    const url = URL.createObjectURL(new Blob([`${list.join('\n')}\n`], { type: 'text/plain;charset=utf-8' }));
    const link = document.createElement('a');
    link.href = url;
    link.download = t('account.twoFactor.fileName');
    // Attached while clicked, and the address kept a moment, so every browser starts the download.
    document.body.append(link);
    link.click();
    link.remove();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
  };

  // A field in error adds the short summary (S1 section 1.2); else the failure: a 422 with no field of
  // this tab, 409 `state_conflict`, the lock with its minutes, too many tries, offline, 500.
  const errors = mode === 'setup' ? codeForm.formState.errors : passwordForm.formState.errors;
  const locked = failure instanceof ApiError && failure.code === 'account_locked' && failure.retryAfter !== null;
  const message =
    Object.keys(errors).length > 0 ? (
      <FailureAlert error={null}>{t('account.twoFactor.summary')}</FailureAlert>
    ) : (
      failure !== null && (
        <FailureAlert error={failure}>{locked ? t('auth.login.locked', { count: minutes((failure as ApiError).retryAfter ?? 0) }) : undefined}</FailureAlert>
      )
    );

  const passwordField = (
    <FormProvider {...passwordForm}>
      <FormField name='current_password' label={t('account.password.current')} required>
        {(props) => (
          <Input.Root hasError={props['aria-invalid']}>
            <Input.Wrapper>
              <Input.Input {...props} {...passwordForm.register('current_password')} type='password' dir='ltr' autoComplete='current-password' />
            </Input.Wrapper>
          </Input.Root>
        )}
      </FormField>
    </FormProvider>
  );

  const codesBlock = codes && <RecoveryCodes codes={codes} onCopy={() => copy(codes.join('\n'), t('account.twoFactor.copied'))} onDownload={() => download(codes)} />;

  let body;
  let save: string | undefined;
  if (waiting) {
    // Just confirmed: the codes, and (when the company requires two-factor) "متابعة"; otherwise the
    // "on" section follows as soon as `GET /api/v1/me` has answered again.
    body = codesBlock;
    save = held ? t('account.twoFactor.continue') : undefined;
  } else if (mode === 'setup' && setup) {
    save = busy ? t('account.twoFactor.confirming') : t('account.twoFactor.confirm');
    body = (
      <FormSection title={t('account.twoFactor.setup')} line={t('account.twoFactor.setupLine')}>
        {/* An image, never markup put into the page: the SVG cannot run anything. */}
        <img
          src={`data:image/svg+xml;charset=utf-8,${encodeURIComponent(setup.qr_svg)}`}
          alt={t('account.twoFactor.qr')}
          className='w-44'
        />
        <dl className='flex flex-col gap-1'>
          <Label.Root asChild>
            <dt>{t('account.twoFactor.key')}</dt>
          </Label.Root>
          <dd className='flex flex-wrap items-center gap-2'>
            <code dir='ltr'>
              {setup.setup_key}
            </code>
            <CompactButton.Root
              type='button'
              variant='ghost'
              size='large'
              aria-label={t('account.twoFactor.copyKey')}
              onClick={() => copy(setup.setup_key, t('account.twoFactor.copied'))}
            >
              <CompactButton.Icon as={RiFileCopyLine} />
            </CompactButton.Root>
          </dd>
        </dl>
        <FormProvider {...codeForm}>
          <fieldset disabled={busy} className='contents'>
            <FormField name='code' label={t('account.twoFactor.code')} hint={t('auth.twoFactor.codeHint')} required>
              {(props) => (
                <Input.Root hasError={props['aria-invalid']}>
                  <Input.Wrapper>
                    <Input.Input {...props} {...codeForm.register('code')} dir='ltr' inputMode='numeric' autoComplete='one-time-code' />
                  </Input.Wrapper>
                </Input.Root>
              )}
            </FormField>
          </fieldset>
        </FormProvider>
        {/* Back to the start, for a user with no authenticator app at hand: nothing is turned on. */}
        <div className='flex'>
          <Button.Root
            type='button'
            variant='neutral'
            mode='stroke'
            size='small'
            disabled={busy}
            onClick={() => {
              setSetup(null);
              codeForm.reset({ code: '' });
              setFocusNext('current_password');
            }}
          >
            {t('confirm.cancel')}
          </Button.Root>
        </div>
      </FormSection>
    );
  } else if (mode === 'on') {
    save = busy ? t('account.twoFactor.creating') : t('account.twoFactor.newCodes');
    body = (
      <>
        {codesBlock}
        <FormSection title={t('account.twoFactor.on')} line={t('account.twoFactor.onLine')}>
          {me.user.two_factor_enabled_at && (
            <dl className='flex flex-col gap-1'>
              <Label.Root asChild>
                <dt>{t('account.twoFactor.since')}</dt>
              </Label.Root>
              <dd>
                <bdi dir='ltr'>{formatMoment(me.user.two_factor_enabled_at)}</bdi>
              </dd>
            </dl>
          )}
          <fieldset disabled={busy} className='contents'>
            {passwordField}
          </fieldset>
          {/* The company that requires two-factor does not let it be turned off (S1-07 part 8). */}
          {!me.require_two_factor && (
            <div className='flex'>
              <Button.Root type='button' variant='error' mode='stroke' size='small' disabled={busy} onClick={askTurnOff}>
                {t('account.twoFactor.turnOff')}
              </Button.Root>
            </div>
          )}
        </FormSection>
        <ConfirmDialog
          open={asking}
          onOpenChange={(open) => {
            setAsking(open);
            if (!open) turnOff.reset();
          }}
          title={t('account.twoFactor.turnOffTitle')}
          body={t('account.twoFactor.turnOffBody')}
          confirmLabel={t('account.twoFactor.turnOff')}
          tone='error'
          onConfirm={async () => {
            try {
              await turnOff.mutateAsync(passwordForm.getValues('current_password'));
            } catch (error) {
              // A wrong password: the dialog closes, the field is cleared, marked and focused, since the
              // dialog has no field to type it again. Anything else is said in the dialog.
              const said = error instanceof ApiError && error.status === 422 ? error.errors.current_password?.[0] : undefined;
              if (!said) throw error;
              passwordForm.resetField('current_password', { defaultValue: '' });
              passwordForm.setError('current_password', { type: 'server', message: said });
              setTimeout(() => passwordForm.setFocus('current_password'));
              return;
            }
            setCodes(null);
            passwordForm.reset({ current_password: '' });
            toast.show({ message: t('account.twoFactor.turnedOff') });
          }}
          error={turnOff.error instanceof ApiError && turnOff.error.status !== 0 ? turnOff.error.message : undefined}
        />
      </>
    );
  } else {
    save = busy ? t('account.twoFactor.starting') : t('account.twoFactor.turnOn');
    body = (
      <FormSection title={t('account.twoFactor.off')} line={t('account.twoFactor.offLine')}>
        <fieldset disabled={busy} className='contents'>
          {passwordField}
        </fieldset>
      </FormSection>
    );
  }

  return {
    body,
    message,
    save: save && (
      <Button.Root type='submit' variant='primary' mode='filled' size='small' disabled={busy} aria-busy={busy}>
        {save}
      </Button.Root>
    ),
    onSubmit: submit,
  };
}

/** The codes, once: a list read left to right, with "نسخ" and "تنزيل". */
function RecoveryCodes({ codes, onCopy, onDownload }: { codes: string[]; onCopy: () => void; onDownload: () => void }) {
  const { t } = useTranslation();
  return (
    <FormSection title={t('account.twoFactor.codes')} line={t('account.twoFactor.codesLine')}>
      <ol dir='ltr' className='grid grid-cols-2 gap-x-6 gap-y-2'>
        {codes.map((code) => (
          <li key={code}>
            <code>{code}</code>
          </li>
        ))}
      </ol>
      <div className='flex flex-wrap gap-2'>
        <Button.Root type='button' variant='neutral' mode='stroke' size='small' onClick={onCopy}>
          <Button.Icon as={RiFileCopyLine} />
          {t('account.twoFactor.copy')}
        </Button.Root>
        <Button.Root type='button' variant='neutral' mode='stroke' size='small' onClick={onDownload}>
          <Button.Icon as={RiDownloadLine} />
          {t('account.twoFactor.download')}
        </Button.Root>
      </div>
    </FormSection>
  );
}
