import * as React from 'react';
import { Trans, useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import {
  RiAddLine,
  RiArrowLeftSLine,
  RiArrowRightSLine,
  RiCalendarLine,
  RiCheckboxCircleFill,
  RiDeleteBinLine,
  RiDownloadLine,
  RiErrorWarningFill,
  RiFileCopyLine,
  RiFilter3Line,
  RiGoogleFill,
  RiHomeLine,
  RiInformationFill,
  RiLockLine,
  RiMore2Line,
  RiPencilLine,
  RiPrinterLine,
  RiSearchLine,
  RiSettings3Line,
  RiUploadCloud2Line,
} from '@remixicon/react';
import type { DateRange } from 'react-day-picker';
import { ar } from 'react-day-picker/locale';

import * as Accordion from '@/components/ui/accordion';
import * as Alert from '@/components/ui/alert';
import { IconEmptyCompany, IconEmptyUser } from '@/components/ui/avatar-empty-icons';
import * as Avatar from '@/components/ui/avatar';
import * as AvatarGroup from '@/components/ui/avatar-group';
import * as AvatarGroupCompact from '@/components/ui/avatar-group-compact';
import * as Badge from '@/components/ui/badge';
import * as Breadcrumb from '@/components/ui/breadcrumb';
import * as Button from '@/components/ui/button';
import * as ButtonGroup from '@/components/ui/button-group';
import * as Checkbox from '@/components/ui/checkbox';
import * as ColorPicker from '@/components/ui/color-picker';
import * as CommandMenu from '@/components/ui/command-menu';
import * as CompactButton from '@/components/ui/compact-button';
import { Calendar } from '@/components/ui/datepicker';
import * as DigitInput from '@/components/ui/digit-input';
import * as Divider from '@/components/ui/divider';
import * as DotStepper from '@/components/ui/dot-stepper';
import * as Drawer from '@/components/ui/drawer';
import * as Dropdown from '@/components/ui/dropdown';
import * as FancyButton from '@/components/ui/fancy-button';
import * as FileFormatIcon from '@/components/ui/file-format-icon';
import * as FileUpload from '@/components/ui/file-upload';
import * as Hint from '@/components/ui/hint';
import * as HorizontalStepper from '@/components/ui/horizontal-stepper';
import * as Input from '@/components/ui/input';
import * as Kbd from '@/components/ui/kbd';
import * as Label from '@/components/ui/label';
import * as LinkButton from '@/components/ui/link-button';
import * as Modal from '@/components/ui/modal';
import * as Notification from '@/components/ui/notification';
import { NotificationProvider } from '@/components/ui/notification-provider';
import * as Pagination from '@/components/ui/pagination';
import * as Popover from '@/components/ui/popover';
import * as ProgressBar from '@/components/ui/progress-bar';
import * as ProgressCircle from '@/components/ui/progress-circle';
import * as Radio from '@/components/ui/radio';
import * as SegmentedControl from '@/components/ui/segmented-control';
import * as Select from '@/components/ui/select';
import * as Slider from '@/components/ui/slider';
import * as SocialButton from '@/components/ui/social-button';
import * as StatusBadge from '@/components/ui/status-badge';
import { StarRating } from '@/components/ui/svg-rating-icons';
import * as Switch from '@/components/ui/switch';
import * as TabMenuHorizontal from '@/components/ui/tab-menu-horizontal';
import * as TabMenuVertical from '@/components/ui/tab-menu-vertical';
import * as Table from '@/components/ui/table';
import * as Tag from '@/components/ui/tag';
import * as Textarea from '@/components/ui/textarea';
import * as Tooltip from '@/components/ui/tooltip';
import * as VerticalStepper from '@/components/ui/vertical-stepper';
import { notification } from '@/hooks/use-notification';
import { useTheme, type Theme } from '@/hooks/use-theme';

// One section per file of src/components/ui; gallery.test.tsx checks that none is missing.
function Section({ name, children }: { name: string; children: React.ReactNode }) {
  return (
    <section
      data-testid={`ui-${name}`}
      aria-labelledby={`ui-${name}-title`}
      className='flex min-w-0 flex-col gap-4 rounded-20 bg-bg-white-0 p-5 shadow-regular-xs ring-1 ring-inset ring-stroke-soft-200'
    >
      <h2 id={`ui-${name}-title`} dir='ltr' className='self-start font-mono text-label-sm text-text-sub-600'>
        {name}
      </h2>
      <div className='flex flex-wrap items-start gap-3'>{children}</div>
    </section>
  );
}

function Field({ id, label, children }: { id: string; label: string; children: React.ReactNode }) {
  return (
    <div className='flex w-full flex-col gap-1'>
      <Label.Root htmlFor={id}>{label}</Label.Root>
      {children}
    </div>
  );
}

export function UiGallery() {
  const { t } = useTranslation();
  const { theme, setTheme } = useTheme();
  const [params] = useSearchParams();
  const [otp, setOtp] = React.useState('');
  const [modalOpen, setModalOpen] = React.useState(false);
  const [commandOpen, setCommandOpen] = React.useState(false);
  const [range, setRange] = React.useState<DateRange | undefined>({
    from: new Date(2026, 2, 10),
    to: new Date(2026, 2, 13),
  });

  // `?theme=dark` opens the page dark, for the screenshots.
  const wanted = params.get('theme');
  React.useEffect(() => {
    if (wanted === 'dark' || wanted === 'light') setTheme(wanted);
  }, [wanted, setTheme]);
  // The app is light (decision 19): leaving the gallery puts it back.
  React.useEffect(() => () => setTheme('light'), [setTheme]);

  return (
    <main className='min-h-screen bg-bg-weak-50 px-4 py-8 text-text-strong-950 md:px-8'>
      <header className='mx-auto mb-8 flex max-w-[1200px] flex-wrap items-end justify-between gap-4'>
        <div className='flex flex-col gap-1'>
          <h1 className='text-title-h5'>{t('dev.ui.title')}</h1>
          <p className='max-w-[60ch] text-paragraph-sm text-text-sub-600'>{t('dev.ui.intro')}</p>
        </div>
        <SegmentedControl.Root value={theme} onValueChange={(value) => setTheme(value as Theme)}>
          <SegmentedControl.List aria-label={t('dev.ui.theme')} className='w-48'>
            <SegmentedControl.Trigger value='light'>{t('dev.ui.light')}</SegmentedControl.Trigger>
            <SegmentedControl.Trigger value='dark'>{t('dev.ui.dark')}</SegmentedControl.Trigger>
          </SegmentedControl.List>
        </SegmentedControl.Root>
      </header>

      <div className='mx-auto grid max-w-[1200px] grid-cols-1 gap-4 lg:grid-cols-2'>
        <Section name='accordion'>
          <Accordion.Root type='single' collapsible defaultValue='q1' className='w-full space-y-2'>
            <Accordion.Item value='q1'>
              <Accordion.Trigger>
                {t('dev.ui.accordion.q1')}
                <Accordion.Arrow />
              </Accordion.Trigger>
              <Accordion.Content>{t('dev.ui.accordion.a1')}</Accordion.Content>
            </Accordion.Item>
            <Accordion.Item value='q2'>
              <Accordion.Trigger>
                <Accordion.Icon as={RiLockLine} />
                {t('dev.ui.accordion.q2')}
                <Accordion.Arrow />
              </Accordion.Trigger>
              <Accordion.Content>{t('dev.ui.accordion.a2')}</Accordion.Content>
            </Accordion.Item>
          </Accordion.Root>
        </Section>

        <Section name='alert'>
          <Alert.Root variant='lighter' status='success' size='small'>
            <Alert.Icon as={RiCheckboxCircleFill} />
            {t('dev.ui.alert.saved')}
          </Alert.Root>
          <Alert.Root variant='lighter' status='error' size='small'>
            <Alert.Icon as={RiErrorWarningFill} />
            {t('dev.ui.alert.unbalanced')}
          </Alert.Root>
          <Alert.Root variant='stroke' status='warning' size='small'>
            <Alert.Icon as={RiLockLine} />
            {t('dev.ui.alert.locked')}
          </Alert.Root>
          <Alert.Root variant='filled' status='information' size='xsmall'>
            <Alert.Icon as={RiInformationFill} />
            {t('dev.ui.alert.trial')}
          </Alert.Root>
          <Alert.Root variant='stroke' status='information' size='small'>
            <Alert.Icon as={RiInformationFill} />
            {/* a code and an amount read left to right inside the Arabic line (ui-prompts 1.5) */}
            <span>
              <Trans
                i18nKey='dev.ui.mixed'
                values={{ number: 'SI-2026-00042', amount: '1,250.00 ILS' }}
                components={{ num: <bdi dir='ltr' />, amount: <bdi dir='ltr' /> }}
              />
            </span>
          </Alert.Root>
        </Section>

        <Section name='avatar'>
          <Avatar.Root size='48' color='blue'>
            {t('dev.ui.avatar.initials')}
            <Avatar.Indicator position='bottom'>
              <Avatar.Status status='online' />
            </Avatar.Indicator>
          </Avatar.Root>
          <Avatar.Root size='40' color='purple'>
            {t('dev.ui.avatar.initials')}
          </Avatar.Root>
          <Avatar.Root size='40' />
          <Avatar.Root size='32' placeholderType='company' />
        </Section>

        <Section name='avatar-empty-icons'>
          <IconEmptyUser role='img' aria-label={t('dev.ui.avatar.user')} className='size-10 rounded-full bg-bg-soft-200' />
          <IconEmptyCompany role='img' aria-label={t('dev.ui.avatar.company')} className='size-10 rounded-full bg-bg-soft-200' />
        </Section>

        <Section name='avatar-group'>
          <AvatarGroup.Root size='32'>
            <Avatar.Root color='blue'>{t('dev.ui.avatar.initials')}</Avatar.Root>
            <Avatar.Root color='sky'>{t('dev.ui.avatar.initials')}</Avatar.Root>
            <Avatar.Root color='yellow'>{t('dev.ui.avatar.initials')}</Avatar.Root>
            <AvatarGroup.Overflow>
              <bdi dir='ltr'>+3</bdi>
            </AvatarGroup.Overflow>
          </AvatarGroup.Root>
        </Section>

        <Section name='avatar-group-compact'>
          <AvatarGroupCompact.Root size='32'>
            <AvatarGroupCompact.Stack>
              <Avatar.Root color='blue'>{t('dev.ui.avatar.initials')}</Avatar.Root>
              <Avatar.Root color='red'>{t('dev.ui.avatar.initials')}</Avatar.Root>
            </AvatarGroupCompact.Stack>
            <AvatarGroupCompact.Overflow>
              <bdi dir='ltr'>+5</bdi>
            </AvatarGroupCompact.Overflow>
          </AvatarGroupCompact.Root>
        </Section>

        <Section name='badge'>
          <Badge.Root color='gray' variant='lighter'>
            {t('dev.ui.status.draft')}
          </Badge.Root>
          <Badge.Root color='green' variant='lighter'>
            <Badge.Dot />
            {t('dev.ui.status.paid')}
          </Badge.Root>
          <Badge.Root color='red' variant='light'>
            {t('dev.ui.status.overdue')}
          </Badge.Root>
          <Badge.Root color='blue' variant='filled' square>
            12
          </Badge.Root>
          <Badge.Root color='orange' variant='stroke' size='medium' disabled>
            {t('dev.ui.states.disabled')}
          </Badge.Root>
        </Section>

        <Section name='breadcrumb'>
          <Breadcrumb.Root>
            <Breadcrumb.Item>
              <Breadcrumb.Icon as={RiHomeLine} />
              {t('dev.ui.breadcrumb.sales')}
            </Breadcrumb.Item>
            <Breadcrumb.ArrowIcon as={RiArrowRightSLine} className='mirror-rtl' />
            <Breadcrumb.Item>{t('dev.ui.breadcrumb.invoices')}</Breadcrumb.Item>
            <Breadcrumb.ArrowIcon as={RiArrowRightSLine} className='mirror-rtl' />
            <Breadcrumb.Item active>
              <bdi>SI-2026-00042</bdi>
            </Breadcrumb.Item>
          </Breadcrumb.Root>
        </Section>

        <Section name='button'>
          <Button.Root variant='primary' mode='filled'>
            <Button.Icon as={RiAddLine} />
            {t('dev.ui.actions.add')}
          </Button.Root>
          <Button.Root variant='neutral' mode='stroke'>
            <Button.Icon as={RiPrinterLine} />
            {t('dev.ui.actions.print')}
          </Button.Root>
          <Button.Root variant='neutral' mode='ghost' size='small'>
            {t('dev.ui.actions.cancel')}
          </Button.Root>
          <Button.Root variant='error' mode='lighter' size='small'>
            <Button.Icon as={RiDeleteBinLine} />
            {t('dev.ui.actions.delete')}
          </Button.Root>
          <Button.Root variant='primary' mode='filled' size='xsmall' disabled>
            {t('dev.ui.states.disabled')}
          </Button.Root>
          <Button.Root variant='primary' mode='filled' size='small' disabled aria-busy='true'>
            {t('dev.ui.states.loading')}
          </Button.Root>
          <Button.Root variant='neutral' mode='stroke' size='small'>
            {t('dev.ui.longLabel')}
          </Button.Root>
        </Section>

        <Section name='button-group'>
          <ButtonGroup.Root size='small'>
            <ButtonGroup.Item>{t('dev.ui.period.day')}</ButtonGroup.Item>
            <ButtonGroup.Item>{t('dev.ui.period.month')}</ButtonGroup.Item>
            <ButtonGroup.Item>
              <ButtonGroup.Icon as={RiCalendarLine} />
              {t('dev.ui.period.year')}
            </ButtonGroup.Item>
          </ButtonGroup.Root>
        </Section>

        <Section name='checkbox'>
          <div className='flex items-center gap-2'>
            <Checkbox.Root id='ui-remember' defaultChecked />
            <Label.Root htmlFor='ui-remember'>{t('dev.ui.fields.remember')}</Label.Root>
          </div>
          <div className='flex items-center gap-2'>
            <Checkbox.Root id='ui-some' checked='indeterminate' />
            <Label.Root htmlFor='ui-some'>{t('dev.ui.menu.group')}</Label.Root>
          </div>
          <div className='flex items-center gap-2'>
            <Checkbox.Root id='ui-off' disabled />
            <Label.Root htmlFor='ui-off' disabled>
              {t('dev.ui.states.disabled')}
            </Label.Root>
          </div>
        </Section>

        <Section name='color-picker'>
          <ColorPicker.Root defaultValue='#335cff'>
            <div className='flex w-full max-w-[260px] flex-col gap-3'>
              <ColorPicker.Area
                aria-label={t('dev.ui.fields.colourArea')}
                colorSpace='hsb'
                xChannel='saturation'
                yChannel='brightness'
                className='h-[120px] w-full rounded-lg'
              >
                <ColorPicker.Thumb className='ring-white' />
              </ColorPicker.Area>
              <ColorPicker.Slider aria-label={t('dev.ui.fields.hue')} colorSpace='hsb' channel='hue'>
                <ColorPicker.SliderTrack className='h-2'>
                  <ColorPicker.Thumb className='top-1/2' />
                </ColorPicker.SliderTrack>
              </ColorPicker.Slider>
              <ColorPicker.SwatchPicker aria-label={t('dev.ui.fields.colour')} className='flex gap-1'>
                {['#335cff', '#1fc16b', '#fb3748', '#f6b51e'].map((colour) => (
                  <ColorPicker.SwatchPickerItem key={colour} color={colour}>
                    <ColorPicker.Swatch />
                  </ColorPicker.SwatchPickerItem>
                ))}
              </ColorPicker.SwatchPicker>
            </div>
          </ColorPicker.Root>
        </Section>

        <Section name='command-menu'>
          <Button.Root variant='neutral' mode='stroke' size='small' onClick={() => setCommandOpen(true)}>
            <Button.Icon as={RiSearchLine} />
            {t('dev.ui.actions.openCommand')}
          </Button.Root>
          <CommandMenu.Dialog open={commandOpen} onOpenChange={setCommandOpen}>
            <CommandMenu.DialogTitle className='sr-only'>{t('dev.ui.command.title')}</CommandMenu.DialogTitle>
            <CommandMenu.DialogDescription className='sr-only'>
              {t('dev.ui.command.description')}
            </CommandMenu.DialogDescription>
            <div className='group/cmd-input flex h-12 w-full items-center gap-2 px-5'>
              <RiSearchLine className='size-5 shrink-0 text-text-soft-400' />
              <CommandMenu.Input placeholder={t('dev.ui.command.placeholder')} />
            </div>
            <CommandMenu.List>
              <CommandMenu.Group heading={t('dev.ui.command.group')}>
                <CommandMenu.Item>{t('dev.ui.command.accounts')}</CommandMenu.Item>
                <CommandMenu.Item>{t('dev.ui.command.entries')}</CommandMenu.Item>
                <CommandMenu.Item>{t('dev.ui.command.invoices')}</CommandMenu.Item>
              </CommandMenu.Group>
            </CommandMenu.List>
            <CommandMenu.Footer>
              <div className='flex items-center gap-2 text-paragraph-xs text-text-sub-600'>
                <CommandMenu.FooterKeyBox>↓</CommandMenu.FooterKeyBox>
                {t('dev.ui.command.navigate')}
              </div>
              <div className='flex items-center gap-2 text-paragraph-xs text-text-sub-600'>
                <CommandMenu.FooterKeyBox>↵</CommandMenu.FooterKeyBox>
                {t('dev.ui.command.select')}
              </div>
            </CommandMenu.Footer>
          </CommandMenu.Dialog>
        </Section>

        <Section name='compact-button'>
          <CompactButton.Root variant='stroke' aria-label={t('dev.ui.actions.edit')}>
            <CompactButton.Icon as={RiPencilLine} />
          </CompactButton.Root>
          <CompactButton.Root variant='ghost' aria-label={t('dev.ui.actions.more')}>
            <CompactButton.Icon as={RiMore2Line} />
          </CompactButton.Root>
          <CompactButton.Root variant='white' fullRadius aria-label={t('dev.ui.actions.export')}>
            <CompactButton.Icon as={RiDownloadLine} />
          </CompactButton.Root>
          <CompactButton.Root variant='stroke' disabled aria-label={t('dev.ui.states.disabled')}>
            <CompactButton.Icon as={RiDeleteBinLine} />
          </CompactButton.Root>
        </Section>

        <Section name='datepicker'>
          <div className='overflow-x-auto rounded-2xl ring-1 ring-inset ring-stroke-soft-200'>
            <Calendar
              mode='range'
              locale={ar}
              defaultMonth={new Date(2026, 2, 1)}
              selected={range}
              onSelect={setRange}
            />
          </div>
        </Section>

        <Section name='digit-input'>
          <div className='flex flex-col gap-1'>
            <span id='ui-otp' className='text-label-sm text-text-strong-950'>
              {t('dev.ui.fields.otp')}
            </span>
            <div role='group' aria-labelledby='ui-otp'>
              <DigitInput.Root numInputs={6} value={otp} onChange={setOtp} />
            </div>
          </div>
        </Section>

        <Section name='divider'>
          <div className='flex w-full flex-col gap-4'>
            <Divider.Root variant='line' />
            <Divider.Root variant='line-text'>{t('dev.ui.divider')}</Divider.Root>
            <Divider.Root variant='text'>{t('dev.ui.menu.group')}</Divider.Root>
          </div>
        </Section>

        <Section name='dot-stepper'>
          <DotStepper.Root aria-label={t('dev.ui.steps.company')}>
            <DotStepper.Item active aria-label={t('dev.ui.steps.company')} />
            <DotStepper.Item aria-label={t('dev.ui.steps.year')} />
            <DotStepper.Item aria-label={t('dev.ui.steps.accounts')} />
          </DotStepper.Root>
        </Section>

        <Section name='drawer'>
          <Drawer.Root>
            <Drawer.Trigger asChild>
              <Button.Root variant='neutral' mode='stroke' size='small'>
                {t('dev.ui.drawer.title')}
              </Button.Root>
            </Drawer.Trigger>
            <Drawer.Content aria-describedby={undefined}>
              <Drawer.Header>
                <Drawer.Title>{t('dev.ui.drawer.title')}</Drawer.Title>
              </Drawer.Header>
              <Drawer.Body className='p-5 text-paragraph-sm text-text-sub-600'>{t('dev.ui.drawer.body')}</Drawer.Body>
              <Drawer.Footer>
                <Drawer.Close asChild>
                  <Button.Root variant='neutral' mode='stroke' size='small' className='w-full'>
                    {t('dev.ui.actions.cancel')}
                  </Button.Root>
                </Drawer.Close>
              </Drawer.Footer>
            </Drawer.Content>
          </Drawer.Root>
        </Section>

        <Section name='dropdown'>
          <Dropdown.Root>
            <Dropdown.Trigger asChild>
              <Button.Root variant='neutral' mode='stroke' size='small'>
                {t('dev.ui.actions.more')}
                <Button.Icon as={RiMore2Line} />
              </Button.Root>
            </Dropdown.Trigger>
            <Dropdown.Content align='start'>
              <Dropdown.Label>{t('dev.ui.menu.group')}</Dropdown.Label>
              <Dropdown.Item>
                <Dropdown.ItemIcon as={RiPencilLine} />
                {t('dev.ui.actions.edit')}
              </Dropdown.Item>
              <Dropdown.Item>
                <Dropdown.ItemIcon as={RiFileCopyLine} />
                {t('dev.ui.menu.copy')}
              </Dropdown.Item>
              <Dropdown.MenuSub>
                <Dropdown.MenuSubTrigger>
                  <Dropdown.ItemIcon as={RiDownloadLine} />
                  {t('dev.ui.actions.export')}
                </Dropdown.MenuSubTrigger>
                <Dropdown.MenuSubContent>
                  <Dropdown.Item>{t('dev.ui.actions.exportExcel')}</Dropdown.Item>
                  <Dropdown.Item>{t('dev.ui.actions.exportPdf')}</Dropdown.Item>
                </Dropdown.MenuSubContent>
              </Dropdown.MenuSub>
              <Dropdown.Item disabled>
                <Dropdown.ItemIcon as={RiDeleteBinLine} />
                {t('dev.ui.actions.delete')}
              </Dropdown.Item>
            </Dropdown.Content>
          </Dropdown.Root>
        </Section>

        <Section name='fancy-button'>
          <FancyButton.Root variant='primary' size='small'>
            {t('dev.ui.actions.post')}
          </FancyButton.Root>
          <FancyButton.Root variant='neutral' size='small'>
            {t('dev.ui.actions.save')}
          </FancyButton.Root>
          <FancyButton.Root variant='basic' size='small'>
            {t('dev.ui.actions.cancel')}
          </FancyButton.Root>
          <FancyButton.Root variant='destructive' size='small' disabled>
            {t('dev.ui.actions.delete')}
          </FancyButton.Root>
        </Section>

        <Section name='file-format-icon'>
          <FileFormatIcon.Root format='PDF' color='red' />
          <FileFormatIcon.Root format='XLS' color='green' />
          <FileFormatIcon.Root format='CSV' color='blue' size='small' />
        </Section>

        <Section name='file-upload'>
          <FileUpload.Root htmlFor='ui-upload' className='w-full'>
            <input id='ui-upload' type='file' className='sr-only' />
            <FileUpload.Icon as={RiUploadCloud2Line} />
            <div className='space-y-1.5'>
              <div className='text-label-sm text-text-strong-950'>{t('dev.ui.upload.title')}</div>
              <div className='text-paragraph-xs text-text-sub-600'>{t('dev.ui.upload.hint')}</div>
            </div>
            <FileUpload.Button>{t('dev.ui.upload.button')}</FileUpload.Button>
          </FileUpload.Root>
        </Section>

        <Section name='hint'>
          <Hint.Root>
            <Hint.Icon as={RiInformationFill} />
            {t('dev.ui.fields.hint')}
          </Hint.Root>
          <Hint.Root hasError>
            <Hint.Icon as={RiErrorWarningFill} />
            {t('dev.ui.fields.required')}
          </Hint.Root>
          <Hint.Root disabled>
            <Hint.Icon as={RiInformationFill} />
            {t('dev.ui.states.disabled')}
          </Hint.Root>
        </Section>

        <Section name='horizontal-stepper'>
          <HorizontalStepper.Root>
            <HorizontalStepper.Item state='completed'>
              <HorizontalStepper.ItemIndicator>1</HorizontalStepper.ItemIndicator>
              {t('dev.ui.steps.company')}
            </HorizontalStepper.Item>
            <HorizontalStepper.SeparatorIcon />
            <HorizontalStepper.Item state='active'>
              <HorizontalStepper.ItemIndicator>2</HorizontalStepper.ItemIndicator>
              {t('dev.ui.steps.year')}
            </HorizontalStepper.Item>
            <HorizontalStepper.SeparatorIcon />
            <HorizontalStepper.Item state='default'>
              <HorizontalStepper.ItemIndicator>3</HorizontalStepper.ItemIndicator>
              {t('dev.ui.steps.accounts')}
            </HorizontalStepper.Item>
          </HorizontalStepper.Root>
        </Section>

        <Section name='input'>
          <Field id='ui-customer' label={t('dev.ui.fields.customer')}>
            <Input.Root>
              <Input.Wrapper>
                <Input.Icon as={RiSearchLine} />
                <Input.Input id='ui-customer' placeholder={t('dev.ui.fields.customerPlaceholder')} />
              </Input.Wrapper>
            </Input.Root>
          </Field>
          <Field id='ui-amount' label={t('dev.ui.fields.amount')}>
            <Input.Root size='small'>
              <Input.Wrapper>
                <Input.Input id='ui-amount' dir='ltr' inputMode='decimal' defaultValue='1,250.00' className='text-end tabular-nums' />
              </Input.Wrapper>
              <Input.Affix>ILS</Input.Affix>
            </Input.Root>
          </Field>
          <Field id='ui-email' label={t('dev.ui.fields.email')}>
            <Input.Root hasError>
              <Input.Wrapper>
                <Input.Input id='ui-email' dir='ltr' type='email' aria-invalid='true' aria-describedby='ui-email-error' />
              </Input.Wrapper>
            </Input.Root>
            <Hint.Root hasError id='ui-email-error'>
              <Hint.Icon as={RiErrorWarningFill} />
              {t('dev.ui.fields.required')}
            </Hint.Root>
          </Field>
          <Field id='ui-disabled' label={t('dev.ui.states.disabled')}>
            <Input.Root size='xsmall'>
              <Input.Wrapper>
                <Input.Input id='ui-disabled' disabled defaultValue={t('dev.ui.longLabel')} />
              </Input.Wrapper>
            </Input.Root>
          </Field>
        </Section>

        <Section name='kbd'>
          <Kbd.Root dir='ltr'>Ctrl S</Kbd.Root>
          <Kbd.Root dir='ltr'>/</Kbd.Root>
        </Section>

        <Section name='label'>
          <Label.Root htmlFor='ui-customer'>
            {t('dev.ui.fields.customer')}
            <Label.Asterisk />
          </Label.Root>
          <Label.Root htmlFor='ui-notes'>
            {t('dev.ui.fields.notes')}
            <Label.Sub>{t('dev.ui.fields.optional')}</Label.Sub>
          </Label.Root>
          <Label.Root disabled>{t('dev.ui.states.disabled')}</Label.Root>
        </Section>

        <Section name='link-button'>
          <LinkButton.Root variant='primary' size='medium' underline>
            {t('dev.ui.actions.showAll')}
            <LinkButton.Icon as={RiArrowRightSLine} className='mirror-rtl' />
          </LinkButton.Root>
          <LinkButton.Root variant='gray' size='small'>
            {t('dev.ui.actions.open')}
          </LinkButton.Root>
          <LinkButton.Root variant='error' size='small' disabled>
            {t('dev.ui.actions.delete')}
          </LinkButton.Root>
        </Section>

        <Section name='modal'>
          <Modal.Root open={modalOpen} onOpenChange={setModalOpen}>
            <Modal.Trigger asChild>
              <Button.Root variant='primary' mode='filled' size='small'>
                {t('dev.ui.actions.post')}
              </Button.Root>
            </Modal.Trigger>
            <Modal.Content>
              <Modal.Header
                icon={RiInformationFill}
                title={t('dev.ui.modal.title')}
                description={t('dev.ui.modal.description')}
              />
              <Modal.Footer>
                <Button.Root variant='primary' mode='filled' size='small' className='w-full'>
                  {t('dev.ui.actions.post')}
                </Button.Root>
                <Modal.Close asChild>
                  <Button.Root variant='neutral' mode='stroke' size='small' className='w-full' autoFocus>
                    {t('dev.ui.actions.cancel')}
                  </Button.Root>
                </Modal.Close>
              </Modal.Footer>
            </Modal.Content>
          </Modal.Root>
        </Section>

        <Section name='notification'>
          <Button.Root
            variant='neutral'
            mode='stroke'
            size='small'
            onClick={() =>
              notification({
                status: 'success',
                title: t('dev.ui.notification.title'),
                description: t('dev.ui.notification.description'),
              })
            }
          >
            {t('dev.ui.actions.notify')}
          </Button.Root>
          <Notification.Provider>
            <Notification.Viewport />
          </Notification.Provider>
        </Section>

        <Section name='notification-provider'>
          <NotificationProvider />
        </Section>

        <Section name='pagination'>
          <Pagination.Root variant='basic' aria-label={t('dev.ui.pagination')}>
            <Pagination.NavButton aria-label={t('dev.ui.actions.previous')}>
              <Pagination.NavIcon as={RiArrowLeftSLine} className='mirror-rtl' />
            </Pagination.NavButton>
            <Pagination.Item current>1</Pagination.Item>
            <Pagination.Item>2</Pagination.Item>
            <Pagination.Item>3</Pagination.Item>
            <Pagination.Item>10</Pagination.Item>
            <Pagination.NavButton aria-label={t('dev.ui.actions.next')}>
              <Pagination.NavIcon as={RiArrowRightSLine} className='mirror-rtl' />
            </Pagination.NavButton>
          </Pagination.Root>
        </Section>

        <Section name='popover'>
          <Popover.Root>
            <Popover.Trigger asChild>
              <Button.Root variant='neutral' mode='stroke' size='small'>
                <Button.Icon as={RiFilter3Line} />
                {t('dev.ui.actions.filter')}
              </Button.Root>
            </Popover.Trigger>
            <Popover.Content align='start' showArrow className='w-[280px]'>
              <div className='space-y-1'>
                <div className='text-label-sm text-text-strong-950'>{t('dev.ui.popover.title')}</div>
                <p className='text-paragraph-xs text-text-sub-600'>{t('dev.ui.popover.body')}</p>
              </div>
            </Popover.Content>
          </Popover.Root>
        </Section>

        <Section name='progress-bar'>
          <div className='flex w-full flex-col gap-2'>
            <span className='text-paragraph-xs text-text-sub-600'>{t('dev.ui.progress')}</span>
            <ProgressBar.Root value={60} aria-label={t('dev.ui.progress')} />
            <ProgressBar.Root value={30} color='red' aria-label={t('dev.ui.progress')} />
          </div>
        </Section>

        <Section name='progress-circle'>
          <ProgressCircle.Root value={60} size='56' aria-label={t('dev.ui.progress')}>
            <span dir='ltr' className='text-label-xs'>
              60%
            </span>
          </ProgressCircle.Root>
        </Section>

        <Section name='radio'>
          <Radio.Group defaultValue='cash' aria-label={t('dev.ui.fields.paymentMethod')} className='flex flex-col gap-2'>
            {(['cash', 'cheque', 'transfer'] as const).map((method) => (
              <div key={method} className='flex items-center gap-2'>
                <Radio.Item value={method} id={`ui-pay-${method}`} disabled={method === 'transfer'} />
                <Label.Root htmlFor={`ui-pay-${method}`} disabled={method === 'transfer'}>
                  {t(`dev.ui.payment.${method}`)}
                </Label.Root>
              </div>
            ))}
          </Radio.Group>
        </Section>

        <Section name='segmented-control'>
          <SegmentedControl.Root defaultValue='month' className='w-full max-w-[320px]'>
            <SegmentedControl.List aria-label={t('dev.ui.period.month')}>
              <SegmentedControl.Trigger value='day'>{t('dev.ui.period.day')}</SegmentedControl.Trigger>
              <SegmentedControl.Trigger value='month'>{t('dev.ui.period.month')}</SegmentedControl.Trigger>
              <SegmentedControl.Trigger value='year'>{t('dev.ui.period.year')}</SegmentedControl.Trigger>
            </SegmentedControl.List>
          </SegmentedControl.Root>
        </Section>

        <Section name='select'>
          <Field id='ui-currency' label={t('dev.ui.fields.currency')}>
            <Select.Root defaultValue='ils'>
              <Select.Trigger id='ui-currency'>
                <Select.Value placeholder={t('dev.ui.fields.currencyPlaceholder')} />
              </Select.Trigger>
              <Select.Content>
                {(['ils', 'jod', 'usd'] as const).map((code) => (
                  <Select.Item key={code} value={code}>
                    {t(`dev.ui.currencies.${code}`)}
                  </Select.Item>
                ))}
              </Select.Content>
            </Select.Root>
          </Field>
          <Field id='ui-currency-error' label={t('dev.ui.states.error')}>
            <Select.Root size='small' hasError>
              <Select.Trigger id='ui-currency-error'>
                <Select.Value placeholder={t('dev.ui.fields.currencyPlaceholder')} />
              </Select.Trigger>
              <Select.Content>
                <Select.Item value='ils'>{t('dev.ui.currencies.ils')}</Select.Item>
              </Select.Content>
            </Select.Root>
          </Field>
        </Section>

        <Section name='slider'>
          <div className='flex w-full flex-col gap-2'>
            <span className='text-paragraph-xs text-text-sub-600'>{t('dev.ui.fields.discount')}</span>
            <Slider.Root defaultValue={[25]} max={100} step={5}>
              <Slider.Thumb aria-label={t('dev.ui.fields.discount')} />
            </Slider.Root>
          </div>
        </Section>

        <Section name='social-button'>
          <SocialButton.Root brand='google' mode='stroke'>
            <SocialButton.Icon as={RiGoogleFill} />
            {t('dev.ui.social')}
          </SocialButton.Root>
        </Section>

        <Section name='status-badge'>
          <StatusBadge.Root status='completed'>
            <StatusBadge.Icon as={RiCheckboxCircleFill} />
            {t('dev.ui.status.posted')}
          </StatusBadge.Root>
          <StatusBadge.Root status='pending'>
            <StatusBadge.Dot />
            {t('dev.ui.status.draft')}
          </StatusBadge.Root>
          <StatusBadge.Root status='failed' variant='light'>
            {t('dev.ui.status.rejected')}
          </StatusBadge.Root>
          <StatusBadge.Root status='disabled'>{t('dev.ui.status.cancelled')}</StatusBadge.Root>
        </Section>

        <Section name='svg-rating-icons'>
          <div role='img' aria-label={t('dev.ui.rating')} className='flex'>
            <StarRating rating={3.5} />
          </div>
        </Section>

        <Section name='switch'>
          <div className='flex items-center gap-2'>
            <Switch.Root id='ui-2fa' defaultChecked />
            <Label.Root htmlFor='ui-2fa'>{t('dev.ui.fields.twoFactor')}</Label.Root>
          </div>
          <div className='flex items-center gap-2'>
            <Switch.Root id='ui-2fa-off' />
            <Label.Root htmlFor='ui-2fa-off'>{t('dev.ui.fields.twoFactor')}</Label.Root>
          </div>
          <div className='flex items-center gap-2'>
            <Switch.Root id='ui-2fa-disabled' disabled />
            <Label.Root htmlFor='ui-2fa-disabled' disabled>
              {t('dev.ui.states.disabled')}
            </Label.Root>
          </div>
        </Section>

        <Section name='tab-menu-horizontal'>
          <TabMenuHorizontal.Root defaultValue='general' className='w-full'>
            <TabMenuHorizontal.List>
              <TabMenuHorizontal.Trigger value='general'>
                <TabMenuHorizontal.Icon as={RiSettings3Line} />
                {t('dev.ui.tabs.general')}
              </TabMenuHorizontal.Trigger>
              <TabMenuHorizontal.Trigger value='addresses'>{t('dev.ui.tabs.addresses')}</TabMenuHorizontal.Trigger>
              <TabMenuHorizontal.Trigger value='taxes'>{t('dev.ui.tabs.taxes')}</TabMenuHorizontal.Trigger>
            </TabMenuHorizontal.List>
            <TabMenuHorizontal.Content value='general' className='pt-3 text-paragraph-sm text-text-sub-600'>
              {t('dev.ui.tabs.generalBody')}
            </TabMenuHorizontal.Content>
            <TabMenuHorizontal.Content value='addresses' className='pt-3 text-paragraph-sm text-text-sub-600'>
              {t('dev.ui.tabs.addressesBody')}
            </TabMenuHorizontal.Content>
            <TabMenuHorizontal.Content value='taxes' className='pt-3 text-paragraph-sm text-text-sub-600'>
              {t('dev.ui.tabs.taxesBody')}
            </TabMenuHorizontal.Content>
          </TabMenuHorizontal.Root>
        </Section>

        <Section name='tab-menu-vertical'>
          <TabMenuVertical.Root defaultValue='general' className='w-full max-w-[260px]'>
            <TabMenuVertical.List>
              {(['general', 'addresses', 'taxes'] as const).map((tab) => (
                <TabMenuVertical.Trigger key={tab} value={tab}>
                  <TabMenuVertical.Icon as={RiSettings3Line} />
                  {t(`dev.ui.tabs.${tab}`)}
                  <TabMenuVertical.ArrowIcon as={RiArrowRightSLine} className='mirror-rtl' />
                </TabMenuVertical.Trigger>
              ))}
            </TabMenuVertical.List>
          </TabMenuVertical.Root>
        </Section>

        <Section name='table'>
          <div className='w-full overflow-x-auto'>
            <Table.Root>
              <Table.Caption className='sr-only'>{t('dev.ui.table.caption')}</Table.Caption>
              <Table.Header>
                <Table.Row>
                  <Table.Head>{t('dev.ui.table.number')}</Table.Head>
                  <Table.Head>{t('dev.ui.table.customer')}</Table.Head>
                  <Table.Head>{t('dev.ui.table.date')}</Table.Head>
                  <Table.Head>{t('dev.ui.table.amount')}</Table.Head>
                  <Table.Head>{t('dev.ui.table.status')}</Table.Head>
                </Table.Row>
              </Table.Header>
              <Table.Body>
                {[
                  { number: 'SI-2026-00042', customer: 'row1', date: '01/03/2026', amount: '1,250.00', status: 'paid' },
                  { number: 'SI-2026-00041', customer: 'row2', date: '28/02/2026', amount: '-30.25', status: 'overdue' },
                  { number: 'SI-2026-00040', customer: 'row3', date: '27/02/2026', amount: '0.00', status: 'draft' },
                ].map((row, i, rows) => (
                  <React.Fragment key={row.number}>
                    <Table.Row>
                      <Table.Cell>
                        <span dir='ltr' className='whitespace-nowrap tabular-nums'>
                          {row.number}
                        </span>
                      </Table.Cell>
                      <Table.Cell>
                        <bdi>{t(`dev.ui.table.${row.customer}`)}</bdi>
                      </Table.Cell>
                      <Table.Cell>
                        <span dir='ltr' className='whitespace-nowrap tabular-nums'>
                          {row.date}
                        </span>
                      </Table.Cell>
                      <Table.Cell>
                        <span dir='ltr' className='whitespace-nowrap tabular-nums'>
                          {row.amount}
                        </span>
                      </Table.Cell>
                      <Table.Cell>{t(`dev.ui.status.${row.status}`)}</Table.Cell>
                    </Table.Row>
                    {i < rows.length - 1 && <Table.RowDivider />}
                  </React.Fragment>
                ))}
              </Table.Body>
            </Table.Root>
          </div>
        </Section>

        <Section name='tag'>
          <Tag.Root>{t('dev.ui.status.paid')}</Tag.Root>
          <Tag.Root variant='gray'>
            {t('dev.ui.tag.branch')}
            <Tag.DismissButton aria-label={t('ui.close')} />
          </Tag.Root>
          <Tag.Root disabled>{t('dev.ui.states.disabled')}</Tag.Root>
        </Section>

        <Section name='textarea'>
          <Field id='ui-notes' label={t('dev.ui.fields.notes')}>
            <Textarea.Root id='ui-notes' placeholder={t('dev.ui.fields.notesPlaceholder')} maxLength={200}>
              <Textarea.CharCounter current={0} max={200} />
            </Textarea.Root>
          </Field>
          <Field id='ui-notes-error' label={t('dev.ui.states.error')}>
            <Textarea.Root id='ui-notes-error' hasError simple defaultValue={t('dev.ui.longLabel')} />
          </Field>
        </Section>

        <Section name='tooltip'>
          <Tooltip.Root>
            <Tooltip.Trigger asChild>
              <Button.Root variant='neutral' mode='stroke' size='small'>
                <Button.Icon as={RiLockLine} />
                {t('dev.ui.actions.post')}
              </Button.Root>
            </Tooltip.Trigger>
            <Tooltip.Content>{t('dev.ui.tooltip')}</Tooltip.Content>
          </Tooltip.Root>
        </Section>

        <Section name='vertical-stepper'>
          <VerticalStepper.Root className='w-full max-w-[320px]'>
            <VerticalStepper.Item state='completed'>
              <VerticalStepper.ItemIndicator />
              {t('dev.ui.steps.company')}
            </VerticalStepper.Item>
            <VerticalStepper.Item state='active'>
              <VerticalStepper.ItemIndicator>2</VerticalStepper.ItemIndicator>
              {t('dev.ui.steps.year')}
              <VerticalStepper.Arrow />
            </VerticalStepper.Item>
            <VerticalStepper.Item state='default'>
              <VerticalStepper.ItemIndicator>3</VerticalStepper.ItemIndicator>
              {t('dev.ui.steps.accounts')}
            </VerticalStepper.Item>
          </VerticalStepper.Root>
        </Section>
      </div>
    </main>
  );
}
