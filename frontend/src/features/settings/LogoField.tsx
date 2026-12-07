import { RiImageLine } from '@remixicon/react';
import { useEffect, useRef, useState, type ChangeEvent } from 'react';
import { useTranslation } from 'react-i18next';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { FormField } from '@/components/shared/form-field';
import { toast } from '@/components/shared/toast';
import * as Button from '@/components/ui/button';
import * as FileUpload from '@/components/ui/file-upload';
import { ApiError } from '@/lib/api';
import { useLogo } from './api';

// "الشعار" of S1-12 (part 2, SB-09): the preview, "رفع" and "إزالة" (after a ConfirmDialog). A file that
// is not PNG or JPEG, or is over 5 MB, is refused before it is sent; the server checks the content
// again and answers `file_invalid`, shown the same way beside the field. The preview reads the logo
// from its own endpoint, never a public link (screens S1, point 19).

const MAX_BYTES = 5 * 1024 * 1024;
const TYPES = ['image/png', 'image/jpeg'];

export function LogoField({ url, company, readOnly }: { url: string | null; company: string; readOnly: boolean }) {
  const { t } = useTranslation();
  const { upload, remove } = useLogo();
  const input = useRef<HTMLInputElement>(null);
  const uploadButton = useRef<HTMLButtonElement>(null);
  const [refusal, setRefusal] = useState<string | null>(null);
  const [confirming, setConfirming] = useState(false);
  // "إزالة", which opened the dialog, is gone after a removal: the focus goes to "رفع" once the dialog
  // has closed, since its focus trap holds the focus while it is open.
  const focusUpload = useRef(false);
  useEffect(() => {
    if (confirming || !focusUpload.current) return;
    focusUpload.current = false;
    requestAnimationFrame(() => uploadButton.current?.focus());
  }, [confirming]);
  // The address stays the same after a new upload: a new query makes the browser load the new file.
  const [version, setVersion] = useState(0);
  const busy = upload.isPending || remove.isPending;
  const invalid = t('settings.company.logoInvalid');

  const send = (event: ChangeEvent<HTMLInputElement>) => {
    const file = event.target.files?.[0];
    event.target.value = ''; // The same file can be chosen again after a refusal.
    if (!file) return;
    // A type the browser cannot name (no extension) goes to the server, which reads the content.
    if ((file.type !== '' && !TYPES.includes(file.type)) || file.size > MAX_BYTES) {
      setRefusal(invalid);
      return;
    }
    setRefusal(null);
    upload.mutate(file, {
      onSuccess: () => {
        setVersion((v) => v + 1);
        toast.show({ message: t('settings.company.logoSaved') });
      },
      onError: (error) => setRefusal(error instanceof ApiError && error.code === 'file_invalid' ? invalid : (error instanceof ApiError && error.message) || t('errors.server.title')),
    });
  };

  return (
    <FormField name='logo' label={t('settings.company.logo')} hint={t('settings.company.logoHint')} errors={refusal ? { logo: [refusal] } : undefined}>
      {(props) => (
        <div className='flex flex-wrap items-center gap-4'>
          <FileUpload.Preview src={url && (version ? `${url}?v=${version}` : url)} alt={t('settings.company.logoAlt', { company })}>
            <RiImageLine aria-hidden />
            {t('settings.company.noLogo')}
          </FileUpload.Preview>
          {!readOnly && (
            <div className='flex gap-2'>
              <input ref={input} type='file' accept={TYPES.join(',')} className='hidden' onChange={send} />
              <Button.Root
                ref={uploadButton}
                id={props.id}
                type='button'
                variant='neutral'
                mode='stroke'
                size='small'
                disabled={busy}
                aria-busy={upload.isPending}
                aria-label={t('settings.company.uploadLabel')}
                aria-describedby={props['aria-describedby']}
                aria-invalid={props['aria-invalid']}
                onClick={() => input.current?.click()}
              >
                {upload.isPending ? t('settings.company.uploading') : t('settings.company.upload')}
              </Button.Root>
              {url && (
                <Button.Root type='button' variant='error' mode='ghost' size='small' disabled={busy} aria-label={t('settings.company.removeLabel')} onClick={() => setConfirming(true)}>
                  {t('settings.company.remove')}
                </Button.Root>
              )}
            </div>
          )}
          <ConfirmDialog
            open={confirming}
            onOpenChange={setConfirming}
            title={t('settings.company.removeTitle')}
            body={t('settings.company.removeBody')}
            confirmLabel={t('settings.company.remove')}
            tone='error'
            error={remove.error instanceof ApiError && remove.error.message ? remove.error.message : undefined}
            onConfirm={() =>
              remove.mutateAsync(undefined, {
                onSuccess: () => {
                  setRefusal(null);
                  toast.show({ message: t('settings.company.logoRemoved') });
                  focusUpload.current = true;
                },
              })
            }
          />
        </div>
      )}
    </FormField>
  );
}
