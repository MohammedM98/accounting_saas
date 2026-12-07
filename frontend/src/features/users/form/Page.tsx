import { zodResolver } from '@hookform/resolvers/zod';
import { useEffect, useState, type KeyboardEvent, type ReactNode } from 'react';
import { Controller, FormProvider, useForm, type Resolver } from 'react-hook-form';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate, useParams } from 'react-router';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { FormField } from '@/components/shared/form-field';
import { FormFacts, FormPage, FormSection } from '@/components/shared/layout/form-page';
import { PageHeader } from '@/components/shared/page-header';
import { StateBlock } from '@/components/shared/state-block';
import { StatusBadge } from '@/components/shared/status-badge';
import { toast } from '@/components/shared/toast';
import * as Button from '@/components/ui/button';
import * as Input from '@/components/ui/input';
import * as LinkButton from '@/components/ui/link-button';
import * as Select from '@/components/ui/select';
import { ApiError } from '@/lib/api';
import { formatMoment } from '@/lib/date';
import { useMe, type Me } from '@/lib/permissions';
import { ErrorPage } from '@/app/errors/ErrorPage';
import { FailureAlert } from '@/features/auth/failure';
import { useActiveBranches, type Branch } from '@/features/branches/api';
import { useRoles, type Role } from '@/features/roles/api';
import { branchOptions, useSaveUser, useUser, useUserAction, type UserRecord } from './api';
import { NO_BRANCH, userSchema, type UserForm, type UserValues } from './schema';

// S1-09 User form (docs/screens/S1.md), the pattern screen for every simple form (plan B6, conventions
// C6): FormPage with PageHeader, the message area (a 409 or 423, or the summary of a 422 that moves the
// focus to the first field in error), the sections in one column, "حفظ" in the bottom bar on a phone.
// Ctrl+S saves from any field, Enter in a text field saves, Escape is "إلغاء", which asks first when a
// field changed. A read-only company never gets here: the route sends it to the subscription page.
// On edit, the security section switches the user off and on and resets a lost two-factor in place.

const FIELDS = ['name', 'email', 'phone', 'role_id', 'branch_id', 'password', 'password_confirmation'] as const;
type Name = (typeof FIELDS)[number];

export function UserFormPage() {
  const { t } = useTranslation();
  const { id } = useParams();
  const me = useMe();
  const roles = useRoles();
  const branches = useActiveBranches();
  const user = useUser(id);
  const failed = roles.error ?? branches.error ?? user.error;
  const loaded = roles.data && branches.data && me.data && (id === undefined || user.data);

  // A failed reload after the form opened keeps the form and what was typed.
  if (failed && !loaded) {
    // A user of another company is a 404: the page of S1-14 in place of the form.
    return (
      <ErrorPage
        error={failed}
        onRetry={() => void Promise.all([roles.refetch(), branches.refetch(), id === undefined ? null : user.refetch()])}
        retrying={roles.isFetching || branches.isFetching || user.isFetching}
      />
    );
  }
  // An edit waits for a fresh read, so a cached copy is never saved back over another owner's change.
  if (!roles.data || !branches.data || !me.data || (id !== undefined && (!user.data || !user.isFetchedAfterMount))) {
    return (
      <div className='flex flex-col gap-4'>
        <PageHeader title={t(id === undefined ? 'users.form.newTitle' : 'users.form.editTitle')} />
        <StateBlock state='loading' shape='form' />
      </div>
    );
  }
  return <UserFormBody key={id ?? 'new'} me={me.data} roles={roles.data} active={branches.data} user={user.data} />;
}

function UserFormBody({ me, roles, active, user }: { me: Me; roles: Role[]; active: Branch[]; user: UserRecord | undefined }) {
  const { t } = useTranslation();
  const navigate = useNavigate();
  const save = useSaveUser(user ? String(user.id) : undefined);
  const branches = branchOptions(active, user);
  // The registering owner keeps their role (V-32); only they change their own email and password (decision 51).
  const founder = user?.is_owner === true;
  const founderLocked = founder && user.id !== me.user.id;

  const [passwordOpen, setPasswordOpen] = useState(false);
  const withPassword = !user || passwordOpen;

  const form = useForm<UserForm, unknown, UserValues>({
    // The password is checked only while its fields are shown (always on a new user); the form reads its options each render.
    resolver: (values, context, options) => (zodResolver(userSchema(t, withPassword)) as unknown as Resolver<UserForm, unknown, UserValues>)(values, context, options),
    defaultValues: {
      name: user?.name ?? '',
      email: user?.email ?? '',
      phone: user?.phone ?? '',
      role_id: String(user?.role?.id ?? roles.find((role) => role.key === 'viewer')?.id ?? ''),
      // A new user starts on the company's default branch (S1-09 part 2).
      branch_id: String((user ? user.branch : active.find((branch) => branch.is_default))?.id ?? NO_BRANCH),
      password: '',
      password_confirmation: '',
    },
  });
  const busy = save.isPending;
  const [leaving, setLeaving] = useState(false);

  // An empty form opens on the name (part 4); a refused field takes the focus once the fieldset is enabled again.
  const [focusNext, setFocusNext] = useState<Name | null>(user ? null : 'name');
  useEffect(() => {
    if (!busy && focusNext) form.setFocus(focusNext);
  }, [busy, focusNext, form]);

  const submit = form.handleSubmit((values) => {
    setFocusNext(null);
    save.mutate(values, {
      onSuccess: () => {
        toast.show({
          message: t(user ? 'users.form.saved' : 'users.form.added'),
        });
        void navigate('/users');
      },
      onError: (error) => {
        if (!(error instanceof ApiError && error.status === 422)) return;
        const refused = FIELDS.filter((name) => error.errors[name]?.[0]);
        // A refused password is cleared with its confirmation; every other value stays.
        if (refused.includes('password') || refused.includes('password_confirmation')) {
          form.resetField('password', { defaultValue: '' });
          form.resetField('password_confirmation', { defaultValue: '' });
        }
        for (const name of refused)
          form.setError(name, {
            type: 'server',
            message: error.errors[name]?.[0],
          });
        setFocusNext(refused[0] ?? null);
      },
    });
  });

  const leave = () => {
    if (form.formState.isDirty) setLeaving(true);
    else void navigate('/users');
  };

  const onKeyDown = (event: KeyboardEvent<HTMLFormElement>) => {
    // An open select's list and the dialogs sit outside the form in the page: their keys stay theirs.
    if (!event.currentTarget.contains(event.target as Node)) return;
    if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's') {
      event.preventDefault();
      if (!busy) void submit();
      return;
    }
    if (event.key === 'Escape' && !busy) {
      event.preventDefault();
      leave();
    }
  };

  const invalid = Object.keys(form.formState.errors).length > 0;
  const message = invalid ? (
    <FailureAlert error={null}>{t('users.form.summary')}</FailureAlert>
  ) : (
    // A 409 (`last_owner`, `plan_limit_reached`), a 423, a 422 with no field here, offline or 500.
    save.error && <FailureAlert error={save.error} />
  );

  const text = (
    name: 'name' | 'email' | 'phone',
    type: string,
    autoComplete: string,
    extra: {
      ltr?: boolean;
      readOnly?: boolean;
      hint?: ReactNode;
      required?: boolean;
    } = {},
  ) => (
    <FormField name={name} label={t(`users.form.${name}`)} hint={extra.hint} required={extra.required}>
      {(props) => (
        <Input.Root hasError={props['aria-invalid']}>
          <Input.Wrapper>
            <Input.Input {...props} {...form.register(name)} type={type} dir={extra.ltr ? 'ltr' : undefined} autoComplete={autoComplete} readOnly={extra.readOnly} />
          </Input.Wrapper>
        </Input.Root>
      )}
    </FormField>
  );

  const secret = (name: 'password' | 'password_confirmation', hint?: string) => (
    <FormField name={name} label={t(`users.form.${name}`)} hint={hint} required>
      {(props) => (
        <Input.Root hasError={props['aria-invalid']}>
          <Input.Wrapper>
            <Input.Input {...props} {...form.register(name)} type='password' dir='ltr' autoComplete='new-password' />
          </Input.Wrapper>
        </Input.Root>
      )}
    </FormField>
  );

  const choice = (name: 'role_id' | 'branch_id', options: [string, string][], extra: { disabled?: boolean; hint?: ReactNode; required?: boolean }) => (
    <FormField name={name} label={t(`users.form.${name}`)} hint={extra.hint} required={extra.required} disabled={extra.disabled}>
      {({ id, 'aria-describedby': describedBy, 'aria-invalid': ariaInvalid, disabled }) => (
        <Controller
          name={name}
          control={form.control}
          render={({ field }) => (
            <Select.Root value={field.value} onValueChange={field.onChange} disabled={disabled || busy} hasError={ariaInvalid}>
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

  const roleHint = founder ? (
    t('users.form.founderRole')
  ) : (
    <LinkButton.Root variant='primary' size='small' underline asChild>
      <Link to='/roles'>{t('users.form.rolesLink')}</Link>
    </LinkButton.Root>
  );

  return (
    <>
      <FormPage
        header={<PageHeader title={user ? user.name : t('users.form.newTitle')} unsaved={form.formState.isDirty} autoFocus={Boolean(user)} />}
        main={
          <Button.Root type='submit' variant='primary' mode='filled' size='small' disabled={busy} aria-busy={busy}>
            {busy ? t('users.form.saving') : t('users.form.save')}
          </Button.Root>
        }
        actions={
          <Button.Root type='button' variant='neutral' mode='stroke' size='small' onClick={leave} disabled={busy}>
            {t('users.form.cancel')}
          </Button.Root>
        }
        message={message}
        onSubmit={(event) => void submit(event)}
        onKeyDown={onKeyDown}
      >
        <FormProvider {...form}>
          <fieldset disabled={busy} className='contents'>
            <FormSection title={t('users.form.details')}>
              {text('name', 'text', 'off', { required: true })}
              {text('email', 'email', 'off', {
                ltr: true,
                required: true,
                readOnly: founderLocked,
                hint: founderLocked ? t('users.form.founderLocked') : undefined,
              })}
              {text('phone', 'tel', 'off', { ltr: true })}
            </FormSection>
            <FormSection title={t('users.form.access')}>
              {choice(
                'role_id',
                roles.map((role) => [String(role.id), role.name_ar]),
                { disabled: founder, hint: roleHint, required: true },
              )}
              {choice('branch_id', [[NO_BRANCH, t('users.form.noBranch')], ...branches.map((branch): [string, string] => [String(branch.id), branch.name])], {})}
            </FormSection>
            {/* Another owner never sets the founder's password (decision 51); the email's hint says so. */}
            {!founderLocked && (
              <FormSection title={t('users.form.passwordSection')} line={user && !passwordOpen ? t('users.form.passwordLine') : undefined}>
                {withPassword ? (
                  <>
                    {secret('password', t('auth.reset.passwordHint'))}
                    {secret('password_confirmation')}
                    {user && (
                      <LinkButton.Root
                        type='button'
                        variant='gray'
                        size='medium'
                        className='self-start'
                        onClick={() => {
                          form.resetField('password', { defaultValue: '' });
                          form.resetField('password_confirmation', {
                            defaultValue: '',
                          });
                          setPasswordOpen(false);
                          setFocusNext(null);
                        }}
                      >
                        {t('users.form.keepPassword')}
                      </LinkButton.Root>
                    )}
                  </>
                ) : (
                  <div>
                    <Button.Root
                      type='button'
                      variant='neutral'
                      mode='stroke'
                      size='small'
                      onClick={() => {
                        setPasswordOpen(true);
                        setFocusNext('password');
                      }}
                    >
                      {t('users.form.setPassword')}
                    </Button.Root>
                  </div>
                )}
              </FormSection>
            )}
          </fieldset>
          {user && <Security user={user} founderLocked={founderLocked} />}
        </FormProvider>
      </FormPage>
      <ConfirmDialog
        open={leaving}
        onOpenChange={setLeaving}
        title={t('users.form.leaveTitle')}
        body={t('users.form.leaveBody')}
        confirmLabel={t('users.form.leave')}
        tone='error'
        onConfirm={() => void navigate('/users')}
      />
    </>
  );
}

/** "الأمان والحالة" on an existing user: the status and its switch, two-factor and its reset, the last sign-in. */
function Security({ user, founderLocked }: { user: UserRecord; founderLocked: boolean }) {
  const { t } = useTranslation();
  // Each answer replaces the cached user, so the badges below follow the server.
  const action = useUserAction(String(user.id));
  // `kind` outlives `open`, so the dialog keeps its words while it fades out.
  const [open, setOpen] = useState(false);
  const [kind, setKind] = useState<'deactivate' | 'reset-two-factor'>('deactivate');
  const ask = (next: typeof kind) => {
    setKind(next);
    setOpen(true);
  };
  const busy = action.isPending;
  const serverMessage = action.error instanceof ApiError && action.error.status !== 0 ? action.error.message : undefined;

  return (
    <FormSection title={t('users.form.security')}>
      {/* A switch on refused (`plan_limit_reached`) is said here; the dialogs say their own. */}
      {action.error && !open && <FailureAlert error={action.error} />}
      <FormFacts
        facts={[
          {
            label: t('users.form.status'),
            value: (
              <>
                <StatusBadge kind='user' state={user.is_active ? 'active' : 'inactive'} />
                {/* The registering owner is never switched off (V-32). */}
                {user.is_active ? (
                  !user.is_owner && (
                    <LinkButton.Root type='button' variant='error' size='medium' disabled={busy} onClick={() => ask('deactivate')}>
                      {t('users.form.deactivate')}
                    </LinkButton.Root>
                  )
                ) : (
                  <LinkButton.Root type='button' variant='primary' size='medium' disabled={busy} onClick={() => action.mutate('activate')}>
                    {t('users.form.activate')}
                  </LinkButton.Root>
                )}
              </>
            ),
          },
          {
            label: t('users.form.twoFactor'),
            value: (
              <>
                <StatusBadge kind='two_factor' state={user.two_factor_enabled ? 'enabled' : 'disabled'} />
                {/* Another owner leaves the founder's sign-in alone, as their email and password (decision 51). */}
                {user.two_factor_enabled && !founderLocked && (
                  <LinkButton.Root type='button' variant='error' size='medium' disabled={busy} onClick={() => ask('reset-two-factor')}>
                    {t('users.form.resetTwoFactor')}
                  </LinkButton.Root>
                )}
              </>
            ),
          },
          {
            label: t('users.form.lastLogin'),
            value: user.last_login_at ? formatMoment(user.last_login_at) : t('users.form.neverSignedIn'),
            ltr: Boolean(user.last_login_at),
          },
        ]}
      />
      <ConfirmDialog
        open={open}
        onOpenChange={(next) => {
          if (next) return;
          setOpen(false);
          action.reset();
        }}
        title={t(kind === 'deactivate' ? 'users.list.deactivateTitle' : 'users.form.resetTitle', { name: user.name })}
        body={t(kind === 'deactivate' ? 'users.list.deactivateBody' : 'users.form.resetBody')}
        confirmLabel={t(kind === 'deactivate' ? 'users.form.deactivate' : 'users.form.reset')}
        tone='error'
        onConfirm={() => action.mutateAsync(kind)}
        error={serverMessage}
      />
    </FormSection>
  );
}
