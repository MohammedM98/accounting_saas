import { useSyncExternalStore } from 'react';
import { createPortal } from 'react-dom';
import { useTranslation } from 'react-i18next';
import { DocText } from '@/components/shared/doc-text';
import * as Notification from '@/components/ui/notification';

// Toast (conventions C6, ui-prompts UI-4): a short word that something was done ("حُفظت المسودة"),
// announced politely and closed by itself after a few seconds. Never for an error that needs action:
// that goes to the page's message area, so there is no error tone. `Toaster` is mounted once, in the
// app's providers; any code calls `toast.show`. One of the 14 shared components.

export type ToastTone = 'success' | 'information' | 'warning';

type Item = { id: number; message: string; tone: ToastTone; open: boolean };

/** How long a toast stays, in milliseconds; a hover or a focus inside it pauses the count. */
export const TOAST_DURATION = 5000;
const LIMIT = 3;

let items: Item[] = [];
let seq = 0;
const listeners = new Set<() => void>();

function set(next: Item[]) {
  items = next;
  for (const listener of listeners) listener();
}

function subscribe(listener: () => void) {
  listeners.add(listener);
  return () => listeners.delete(listener);
}

function close(id: number) {
  set(items.map((item) => (item.id === id ? { ...item, open: false } : item)));
  // Removed once its closing slide has run.
  setTimeout(() => set(items.filter((item) => item.id !== id)), 300);
}

export const toast = {
  show({ message, tone = 'success' }: { message: string; tone?: ToastTone }) {
    seq += 1;
    set([...items, { id: seq, message, tone, open: true }].slice(-LIMIT));
  },
};

export function Toaster() {
  const { t } = useTranslation();
  const list = useSyncExternalStore(subscribe, () => items, () => items);
  // On the body, above every layer of the page, wherever the providers sit.
  return createPortal(
    <Notification.Provider duration={TOAST_DURATION} label={t('toast.label')}>
      {list.map((item) => (
        <Notification.Root
          key={item.id}
          // A background toast is read when the reader is free: aria-live="polite".
          type='background'
          open={item.open}
          onOpenChange={(open) => {
            if (!open) close(item.id);
          }}
          status={item.tone}
          variant='stroke'
          description={<DocText>{item.message}</DocText>}
        />
      ))}
      <Notification.Viewport label={t('toast.region')} />
    </Notification.Provider>,
    document.body,
  );
}
