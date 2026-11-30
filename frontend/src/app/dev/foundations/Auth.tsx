import { RiErrorWarningLine, RiEyeLine, RiInformationLine } from '@remixicon/react';
import { useTranslation } from 'react-i18next';
import { AuthPage } from '@/components/shared/layout/auth-page';
import * as Alert from '@/components/ui/alert';
import * as Button from '@/components/ui/button';
import * as Checkbox from '@/components/ui/checkbox';
import * as Input from '@/components/ui/input';
import * as Label from '@/components/ui/label';
import * as LinkButton from '@/components/ui/link-button';
import { useDevState } from './frame';
import { TextField } from './parts';

// `/dev/foundations/auth` (PK-00-P4-10): AuthPage filled with the sign-in form (S1-01). "البيانات"
// carries the notice that brought the user here; "فشل الحفظ" is `invalid_credentials` beside the
// email with the password cleared; "جارٍ الحفظ" is the busy button with the fields disabled.

const STATES = ['data', 'empty', 'saving', 'failed'] as const;

export function AuthFoundation() {
  const { t } = useTranslation();
  const [state, picker] = useDevState(STATES);
  const a = (key: string) => t(`dev.foundations.auth.${key}`);
  const saving = state === 'saving';
  const failed = state === 'failed';

  return (
    <>
      <div className='bg-bg-weak-50 px-4 pt-4'>{picker}</div>
      <AuthPage
        title={a('title')}
        message={
          failed ? (
            <Alert.Root role='alert' variant='lighter' status='error' size='small'>
              <Alert.Icon as={RiErrorWarningLine} />
              {a('failed')}
            </Alert.Root>
          ) : (
            state === 'data' && (
              <Alert.Root variant='lighter' status='information' size='small'>
                <Alert.Icon as={RiInformationLine} />
                {a('sessionEnded')}
              </Alert.Root>
            )
          )
        }
        footer={
          <>
            <LinkButton.Root variant='primary' size='medium'>
              {a('forgot')}
            </LinkButton.Root>
            <LinkButton.Root variant='gray' size='medium'>
              {a('register')}
            </LinkButton.Root>
          </>
        }
      >
        <form noValidate onSubmit={(event) => event.preventDefault()} className='flex flex-col gap-4'>
          <fieldset disabled={saving} className='contents'>
            <TextField id='dev-auth-email' label={a('email')} type='email' ltr defaultValue={state === 'empty' ? '' : 'salma.khatib@alrayan.ps'} error={failed ? a('wrong') : undefined} />
            <div className='flex flex-col gap-1'>
              <Label.Root htmlFor='dev-auth-password'>{a('password')}</Label.Root>
              <Input.Root>
                <Input.Wrapper>
                  <Input.Input id='dev-auth-password' type='password' dir='ltr' className='text-end' defaultValue={state === 'empty' || failed ? '' : 'password-1'} />
                  <button type='button' aria-label={a('show')} className='flex size-5 items-center justify-center text-text-soft-400'>
                    <RiEyeLine className='size-5' aria-hidden />
                  </button>
                </Input.Wrapper>
              </Input.Root>
            </div>
            <Label.Root className='flex items-center gap-2'>
              <Checkbox.Root />
              {a('remember')}
            </Label.Root>
          </fieldset>
          <Button.Root type='submit' variant='primary' mode='filled' size='medium' className='w-full' disabled={saving} aria-busy={saving}>
            {saving ? a('signingIn') : a('signIn')}
          </Button.Root>
        </form>
      </AuthPage>
    </>
  );
}
