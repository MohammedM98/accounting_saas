import { RiAddLine, RiDeleteBinLine, RiDownloadLine, RiHistoryLine, RiPrinterLine, RiArrowGoBackLine } from '@remixicon/react';
import { useState, type ReactNode } from 'react';
import { Trans, useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { ConfirmDialog } from '@/components/shared/confirm-dialog';
import { PageHeader } from '@/components/shared/page-header';
import { STATUS_STATES, StatusBadge, type StatusKind } from '@/components/shared/status-badge';
import { toast, type ToastTone } from '@/components/shared/toast';
import * as Button from '@/components/ui/button';

// /dev/components (ui-prompts UI-4): each shared component in every state, with Arabic data. Each
// step of PK-00-P4-13 to P4-19 adds its components here; after P4-19 it shows all 14.

function Section({ name, children }: { name: string; children: ReactNode }) {
  return (
    <section
      data-testid={`shared-${name}`}
      aria-labelledby={`shared-${name}-title`}
      className='flex min-w-0 flex-col gap-5 rounded-20 bg-bg-white-0 p-5 shadow-regular-xs ring-1 ring-inset ring-stroke-soft-200'
    >
      <h2 id={`shared-${name}-title`} dir='ltr' className='self-start font-mono text-label-sm text-text-sub-600'>
        {name}
      </h2>
      {children}
    </section>
  );
}

/** One example inside a section, under a hairline. */
function Example({ children }: { children: ReactNode }) {
  return <div className='border-t border-stroke-soft-200 pt-5 first-of-type:border-t-0 first-of-type:pt-0'>{children}</div>;
}

type DialogKey = 'post' | 'deactivate' | 'block' | 'failed';
const DIALOGS: DialogKey[] = ['post', 'deactivate', 'block', 'failed'];
const TONES: ToastTone[] = ['success', 'information', 'warning'];
const wait = (ms: number) => new Promise((resolve) => setTimeout(resolve, ms));

export function SharedComponents() {
  const { t } = useTranslation();
  const [params] = useSearchParams();
  const asked = params.get('dialog') as DialogKey | null;
  // `?dialog=post` opens that dialog on load, for the screenshots.
  const [dialog, setDialog] = useState<DialogKey | null>(asked && DIALOGS.includes(asked) ? asked : null);
  const d = (key: string) => t(`dev.components.dialog.${key}`);
  const h = (key: string) => t(`dev.components.header.${key}`);
  const body = (key: DialogKey) => <Trans i18nKey={`dev.components.dialog.${key}.body`} components={{ num: <bdi dir='ltr' className='num' /> }} />;

  const confirm = async (key: DialogKey) => {
    await wait(2000);
    if (key === 'failed') throw new Error('period_locked');
  };

  return (
    <main className='min-h-screen bg-bg-weak-50 px-4 py-8 text-text-strong-950 md:px-8'>
      <div className='mx-auto flex max-w-[1200px] flex-col gap-4'>
        <div className='mb-4'>
          <PageHeader title={t('dev.components.title')} line={t('dev.components.intro')} />
        </div>

        <Section name='PageHeader'>
          <Example>
            <PageHeader
              autoFocus={false}
              title={h('list.title')}
              line={h('list.line')}
              actions={[
                { label: h('list.columns'), onClick: () => {} },
                { label: h('list.export'), icon: RiDownloadLine, onClick: () => {} },
              ]}
              mainAction={{ label: h('list.main'), icon: RiAddLine, onClick: () => {} }}
            />
          </Example>
          <Example>
            <PageHeader
              autoFocus={false}
              title={h('draft.title')}
              status={<StatusBadge kind='entry' state='draft' />}
              unsaved
              menu={[{ label: h('draft.delete'), icon: RiDeleteBinLine, tone: 'error', onClick: () => {} }]}
              actions={[{ label: h('draft.save'), onClick: () => {} }]}
              mainAction={{ label: h('draft.main'), onClick: () => {} }}
            />
          </Example>
          <Example>
            <PageHeader
              autoFocus={false}
              title={h('posted.title')}
              line={h('posted.line')}
              status={<StatusBadge kind='entry' state='posted' />}
              menu={[
                { label: h('posted.reverse'), icon: RiArrowGoBackLine, onClick: () => {} },
                { label: h('posted.history'), icon: RiHistoryLine, onClick: () => {} },
              ]}
              actions={[
                { label: h('posted.pdf'), onClick: () => {} },
                { label: h('posted.print'), icon: RiPrinterLine, onClick: () => {} },
              ]}
            />
          </Example>
          <Example>
            <PageHeader autoFocus={false} title={h('readOnly.title')} line={h('readOnly.line')} status={<StatusBadge kind='subscription' state='expired' />} />
          </Example>
          <Example>
            <PageHeader autoFocus={false} title={h('plain.title')} />
          </Example>
        </Section>

        <Section name='StatusBadge'>
          <dl className='grid gap-x-6 gap-y-4 sm:grid-cols-[max-content_1fr]'>
            {(Object.entries(STATUS_STATES) as [StatusKind, readonly string[]][]).map(([kind, states]) => (
              <div key={kind} className='contents'>
                <dt className='text-label-sm text-text-sub-600 sm:pt-0.5'>{t(`dev.components.kinds.${kind}`)}</dt>
                <dd className='-mt-2 flex flex-wrap gap-2 sm:mt-0'>
                  {states.map((state) => (
                    <StatusBadge key={state} kind={kind} state={state as never} />
                  ))}
                </dd>
              </div>
            ))}
            <dt className='text-label-sm text-text-sub-600 sm:pt-0.5'>{t('dev.components.kinds.overdue')}</dt>
            <dd className='-mt-2 flex flex-wrap gap-2 sm:mt-0'>
              <StatusBadge kind='invoice' state='approved' overdue />
              <StatusBadge kind='invoice' state='partially_paid' overdue />
            </dd>
          </dl>
        </Section>

        <Section name='ConfirmDialog'>
          <p className='text-paragraph-sm text-text-sub-600'>{d('note')}</p>
          <div className='flex flex-wrap gap-2'>
            {DIALOGS.map((key) => (
              <Button.Root key={key} variant='neutral' mode='stroke' size='small' onClick={() => setDialog(key)}>
                {d(`${key}.open`)}
              </Button.Root>
            ))}
          </div>
          {DIALOGS.map((key) => (
            <ConfirmDialog
              key={key}
              open={dialog === key}
              onOpenChange={(open) => setDialog(open ? key : null)}
              title={d(`${key}.title`)}
              body={body(key)}
              confirmLabel={d(`${key}.confirm`)}
              tone={key === 'deactivate' || key === 'block' ? 'error' : 'neutral'}
              typeToConfirm={key === 'block' ? d('block.company') : undefined}
              error={key === 'failed' ? d('failed.error') : undefined}
              onConfirm={() => confirm(key)}
            />
          ))}
        </Section>

        <Section name='Toast'>
          <div className='flex flex-wrap gap-2'>
            {TONES.map((tone) => (
              <Button.Root key={tone} variant='neutral' mode='stroke' size='small' onClick={() => toast.show({ message: t(`dev.components.toast.${tone}`), tone })}>
                {t(`dev.components.toast.show.${tone}`)}
              </Button.Root>
            ))}
          </div>
        </Section>
      </div>
    </main>
  );
}
