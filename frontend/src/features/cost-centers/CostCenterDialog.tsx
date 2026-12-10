import { zodResolver } from '@hookform/resolvers/zod';
import { useState } from 'react';
import { Controller, useForm } from 'react-hook-form';
import { useTranslation } from 'react-i18next';
import { EntityPicker } from '@/components/shared/entity-picker';
import { FormDialog } from '@/components/shared/form-dialog';
import { FormField } from '@/components/shared/form-field';
import { toast } from '@/components/shared/toast';
import * as Input from '@/components/ui/input';
import * as Switch from '@/components/ui/switch';
import { FailureAlert } from '@/features/auth/failure';
import { useSaveCostCenter, type CostCenter } from './api';
import { costCenterSchema, type CostCenterForm, type CostCenterValues } from './schema';

// The dialog form of S2-08 on the shared FormDialog: "مركز تكلفة جديد" or "تعديل مركز تكلفة", the four
// fields of part 2 in one column. The parent is picked among the active groups; "إضافة
// مركز فرعي" opens it under its row. A refused field shows beside it (the code taken, a parent that is
// final or below the center, the kind of a center lines name), any other refusal at the top.

const FIELDS = ['parent_id', 'code', 'name', 'is_group'] as const;
const FORM_ID = 'cost-center-form';
// Active groups only: a switched-off group takes no new center (decision under the delegation).
const GROUPS = { 'filter[is_group]': '1', 'filter[is_active]': '1' };

type Parent = Pick<CostCenter, 'id' | 'code' | 'name'>;

/** `center` for an edit; `parent` for a new center under a group. */
export function CostCenterDialog({ center, parent: under, onClose }: { center?: CostCenter; parent?: Parent; onClose: () => void }) {
  const { t } = useTranslation();
  const save = useSaveCostCenter(center?.id);
  // The picked parent, so the box shows its name; an edit's parent is read by its id.
  const [parent, setParent] = useState<Parent | null>(under ?? null);
  const form = useForm<CostCenterForm, unknown, CostCenterValues>({
    resolver: zodResolver(costCenterSchema(t)),
    defaultValues: {
      parent_id: String(under?.id ?? center?.parent_id ?? ''),
      code: center?.code ?? '',
      name: center?.name ?? '',
      is_group: center?.is_group ?? false,
    },
  });

  const text = (name: 'code' | 'name', ltr = false) => (
    <FormField name={name} label={t(`costCenters.form.${name}`)} required>
      {(props) => (
        <Input.Root hasError={props['aria-invalid']}>
          <Input.Wrapper>
            <Input.Input {...props} {...form.register(name)} dir={ltr ? 'ltr' : undefined} autoComplete='off' />
          </Input.Wrapper>
        </Input.Root>
      )}
    </FormField>
  );

  return (
    <FormDialog
      title={t(center ? 'costCenters.form.editTitle' : 'costCenters.form.newTitle')}
      id={FORM_ID}
      form={form}
      fields={FIELDS}
      save={save}
      onSaved={() => toast.show({ message: t(center ? 'costCenters.form.saved' : 'costCenters.form.added') })}
      onClose={onClose}
      // Opened from the row menu, the opener (the menu item) is gone: the row takes the focus instead.
      returnFocus={() => {
        const row = center ?? under;
        return row ? document.querySelector<HTMLElement>(`tr[data-row-id="${row.id}"]`) : null;
      }}
      failure={FailureAlert}
    >
      <FormField name='parent_id' label={t('costCenters.form.parent_id')} hint={t('costCenters.form.parentHint')}>
        {(props) => (
          <Controller
            name='parent_id'
            control={form.control}
            render={({ field }) => (
              // The picker has no ref of its own: the form focuses its box through this one.
              <div ref={(element) => field.ref({ focus: () => element?.querySelector('input')?.focus() })}>
                <EntityPicker<Parent>
                  {...props}
                  endpoint='/api/v1/cost-centers'
                  params={GROUPS}
                  value={field.value || null}
                  selected={parent}
                  display={{ code: 'code', name: 'name' }}
                  onChange={(picked) => {
                    form.clearErrors('parent_id');
                    setParent(picked);
                    field.onChange(picked ? String(picked.id) : '');
                  }}
                />
              </div>
            )}
          />
        )}
      </FormField>
      {text('code', true)}
      {text('name')}
      <FormField name='is_group' label={t('costCenters.form.is_group')} hint={t('costCenters.form.groupHint')}>
        {(props) => (
          <Controller
            name='is_group'
            control={form.control}
            render={({ field: { ref, value, onChange, onBlur } }) => (
              <Switch.Root
                {...props}
                ref={ref}
                checked={value}
                onCheckedChange={onChange}
                onBlur={onBlur}
                // The last field: Enter saves (part 7), as in a text field; Space still flips it.
                onKeyDown={(event) => {
                  if (event.key !== 'Enter') return;
                  event.preventDefault();
                  document.querySelector<HTMLFormElement>(`#${FORM_ID}`)?.requestSubmit();
                }}
              />
            )}
          />
        )}
      </FormField>
    </FormDialog>
  );
}
