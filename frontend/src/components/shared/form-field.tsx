import { RiErrorWarningFill } from '@remixicon/react';
import { useId, type ReactNode } from 'react';
import { get, useFormContext, useFormState, type Control } from 'react-hook-form';
import * as Hint from '@/components/ui/hint';
import * as Label from '@/components/ui/label';

// FormField (conventions C6, ui-prompts UI-4): the label, one control, its hint and its error, linked
// for screen readers. The error is the server's (`errors` of a 422, keyed by the field's name, as
// `lines.2.debit`) or the one React Hook Form holds for `name`. A screen declares the field; it never
// lays out a label or an error itself. One of the 14 shared components.

/** What the control spreads on its input: every attribute that links it to the field. */
export type FieldControl = {
  id: string;
  name: string;
  'aria-describedby': string | undefined;
  'aria-invalid': true | undefined;
  required: boolean | undefined;
  disabled: boolean | undefined;
};

export type FormFieldProps = {
  /** The form field's name and the key of its server error. */
  name: string;
  label: string;
  hint?: ReactNode;
  required?: boolean;
  disabled?: boolean;
  /** The `errors` of the server's 422 (`ApiError.errors`); the first message for `name` is shown. */
  errors?: Record<string, string[]>;
  /** The control: a layer-2 input, `MoneyInput`, `DateInput` or `EntityPicker`, given the field's attributes. */
  children: (control: FieldControl) => ReactNode;
};

export function FormField(props: FormFieldProps) {
  const form = useFormContext();
  return form ? <WithForm {...props} control={form.control} /> : <Field {...props} />;
}

/** Inside a React Hook Form, the field subscribes to its own error. */
function WithForm({ control, ...props }: FormFieldProps & { control: Control }) {
  const { errors } = useFormState({ control, name: props.name });
  return <Field {...props} formError={(get(errors, props.name) as { message?: string } | undefined)?.message} />;
}

function Field({ name, label, hint, required, disabled, errors, formError, children }: FormFieldProps & { formError?: string }) {
  const id = useId();
  const error = errors?.[name]?.[0] ?? formError;
  const hintId = hint ? `${id}-hint` : undefined;
  const errorId = error ? `${id}-error` : undefined;
  const describedBy = [hintId, errorId].filter(Boolean).join(' ') || undefined;

  return (
    <div data-field={name} className='flex min-w-0 flex-col gap-1'>
      <Label.Root htmlFor={id} disabled={disabled}>
        {label}
        {required && <Label.Asterisk aria-hidden />}
      </Label.Root>
      {children({ id, name, 'aria-describedby': describedBy, 'aria-invalid': error ? true : undefined, required, disabled })}
      {hint && (
        <Hint.Root id={hintId} disabled={disabled}>
          {hint}
        </Hint.Root>
      )}
      {error && (
        <Hint.Root id={errorId} hasError>
          <Hint.Icon as={RiErrorWarningFill} aria-hidden />
          {error}
        </Hint.Root>
      )}
    </div>
  );
}
