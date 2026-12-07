import { useId, useRef, useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import * as Alert from '@/components/ui/alert';
import * as Button from '@/components/ui/button';
import * as Input from '@/components/ui/input';
import * as Label from '@/components/ui/label';
import * as Modal from '@/components/ui/modal';

// ConfirmDialog (conventions C6, ui-prompts UI-4): asks before an action that cannot be taken back
// (posting, approving, reversing, deactivating, blocking a company). It says what will happen in one
// sentence with the API's numbers, opens with the focus on "إلغاء", and Escape cancels; Enter on the
// confirm button confirms. While the action runs the button is busy and the dialog stays open; it
// closes when the action succeeds. One of the 14 shared components.

export type ConfirmDialogProps = {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  title: string;
  /** The sentence of what will happen, with the numbers from the API. */
  body: ReactNode;
  confirmLabel: string;
  tone?: 'neutral' | 'error';
  /** Runs on confirm; the dialog closes when it resolves and stays open when it throws. */
  onConfirm: () => Promise<unknown> | void;
  /** The text to type before the confirm button works (the company's name, for a block). */
  typeToConfirm?: string;
  /** The server's answer when the action failed, shown inside the dialog; a general line when not given. */
  error?: ReactNode;
  /** Where the focus goes once the dialog has closed, when not back to what opened it (that may be gone). */
  returnFocus?: () => HTMLElement | null;
};

export function ConfirmDialog({ open, onOpenChange, title, body, confirmLabel, tone = 'neutral', onConfirm, typeToConfirm, error, returnFocus }: ConfirmDialogProps) {
  const { t } = useTranslation();
  const cancel = useRef<HTMLButtonElement>(null);
  const opener = useRef<HTMLElement | null>(null);
  const [busy, setBusy] = useState(false);
  const [typed, setTyped] = useState('');
  const [failed, setFailed] = useState(false);
  // However the dialog is closed (by itself or by its page), it opens again clean: the typed name
  // never carries over to unlock a block without typing it again.
  const [wasOpen, setWasOpen] = useState(open);
  if (open !== wasOpen) {
    setWasOpen(open);
    if (!open) {
      setTyped('');
      setFailed(false);
    }
  }
  const inputId = useId();
  const locked = typeToConfirm !== undefined && typed.trim() !== typeToConfirm;

  const change = (next: boolean) => {
    if (busy) return;
    onOpenChange(next);
  };

  const confirm = async () => {
    setBusy(true);
    setFailed(false);
    try {
      await onConfirm();
      setBusy(false);
      onOpenChange(false);
    } catch {
      // The dialog stays open to try again, with the server's answer (or a general line) inside it.
      setBusy(false);
      setFailed(true);
    }
  };

  return (
    <Modal.Root open={open} onOpenChange={change}>
      <Modal.Content
        role='alertdialog'
        showClose={false}
        onOpenAutoFocus={(event) => {
          event.preventDefault();
          // The dialog has no trigger of its own: it gives the focus back to whatever opened it.
          opener.current = document.activeElement instanceof HTMLElement ? document.activeElement : null;
          cancel.current?.focus();
        }}
        onCloseAutoFocus={(event) => {
          event.preventDefault();
          (returnFocus?.() ?? opener.current)?.focus();
        }}
        onEscapeKeyDown={(event) => {
          if (busy) event.preventDefault();
        }}
        onInteractOutside={(event) => {
          if (busy) event.preventDefault();
        }}
      >
        <Modal.Header title={title} className='pe-5' />
        <Modal.Body className='flex flex-col gap-4'>
          <Modal.Description className='text-paragraph-sm text-pretty text-text-sub-600'>{body}</Modal.Description>
          {typeToConfirm !== undefined && (
            <div className='flex flex-col gap-1'>
              <Label.Root htmlFor={inputId}>{t('confirm.typeToConfirm', { text: typeToConfirm })}</Label.Root>
              <Input.Root>
                <Input.Wrapper>
                  <Input.Input id={inputId} value={typed} autoComplete='off' disabled={busy} onChange={(event) => setTyped(event.target.value)} />
                </Input.Wrapper>
              </Input.Root>
            </div>
          )}
          {/* Hidden while a retry runs, so an old failure is never read as the new one. */}
          {failed && !busy && (
            <Alert.Root variant='lighter' status='error' size='small' role='alert'>
              {error ?? t('confirm.failed')}
            </Alert.Root>
          )}
        </Modal.Body>
        {/* The confirm button first, at the start side, then "إلغاء" (ui-prompts 1.3, dialog forms). */}
        <Modal.Footer>
          <Button.Root
            variant={tone === 'error' ? 'error' : 'primary'}
            mode='filled'
            size='small'
            className='w-full'
            onClick={() => void confirm()}
            disabled={busy || locked}
            aria-busy={busy}
          >
            {confirmLabel}
          </Button.Root>
          <Button.Root ref={cancel} variant='neutral' mode='stroke' size='small' className='w-full' onClick={() => change(false)} disabled={busy}>
            {t('confirm.cancel')}
          </Button.Root>
        </Modal.Footer>
      </Modal.Content>
    </Modal.Root>
  );
}
