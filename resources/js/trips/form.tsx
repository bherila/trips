import * as React from 'react';

import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';

import { ApiError } from './api';
import type { Traveler } from './types';

const control = 'w-full min-h-9 rounded-md border border-input bg-card px-3 py-1.5 text-base text-foreground sm:text-sm focus-visible:outline-2 focus-visible:outline-ring aria-invalid:border-destructive';

export interface FieldProps {
  label: string;
  error?: string | undefined;
  hint?: string | undefined;
  /** A button under the control. */
  action?: React.ReactNode;
  className?: string | undefined;
}

interface ControlProps { id: string; className: string; 'aria-invalid': boolean; 'aria-describedby': string | undefined }

interface FieldWrapperProps extends FieldProps { children: (props: ControlProps) => React.ReactNode }

/** A labelled control with its error. The child gets the id and the ARIA attributes. */
export function Field({ label, error, hint, action, className, children }: FieldWrapperProps) {
  const id = React.useId();
  const note = error ?? hint;

  return (
    <div className={className}>
      <label htmlFor={id} className='mb-1 block text-sm font-medium'>{label}</label>
      {children({ id, className: control, 'aria-invalid': error !== undefined, 'aria-describedby': note ? `${id}-note` : undefined })}
      {(note || action) && (
        <div className='mt-1 flex flex-wrap items-baseline gap-x-2 text-sm'>
          {note && <span id={`${id}-note`} className={error ? 'text-destructive' : 'text-muted-foreground'}>{note}</span>}
          {action}
        </div>
      )}
    </div>
  );
}

interface TextFieldProps extends FieldProps, Omit<React.ComponentProps<'input'>, 'className' | 'action'> {}

export function TextField({ label, error, hint, action, className, ...input }: TextFieldProps) {
  return <Field label={label} error={error} hint={hint} action={action} className={className}>{(props) => <input {...input} {...props} />}</Field>;
}

interface SelectFieldProps extends FieldProps, Omit<React.ComponentProps<'select'>, 'className'> {}

export function SelectField({ label, error, hint, action, className, ...select }: SelectFieldProps) {
  return <Field label={label} error={error} hint={hint} action={action} className={className}>{(props) => <select {...select} {...props} />}</Field>;
}

interface TextAreaFieldProps extends FieldProps, Omit<React.ComponentProps<'textarea'>, 'className'> {}

export function TextAreaField({ label, error, hint, action, className, ...area }: TextAreaFieldProps) {
  return <Field label={label} error={error} hint={hint} action={action} className={className}>{(props) => <textarea rows={3} {...area} {...props} />}</Field>;
}

interface CheckFieldProps extends React.ComponentProps<'input'> { label: string }

export function CheckField({ label, ...input }: CheckFieldProps) {
  return (
    <label className='flex min-h-9 items-center gap-2 text-sm'>
      <input type='checkbox' className='size-4 accent-primary' {...input} />
      {label}
    </label>
  );
}

interface PeopleProps { legend: string; hint: string; travelers: Traveler[]; chosen: string[]; error: string | undefined; onChange: (chosen: string[]) => void }

/** Chooses some of the trip's travelers. */
export function People({ legend, hint, travelers, chosen, error, onChange }: PeopleProps) {
  return (
    <fieldset>
      <legend className='text-sm font-medium'>{legend}</legend>
      <div className='text-sm text-muted-foreground'>{hint}</div>
      <div className='flex flex-wrap gap-x-5'>
        {travelers.map(({ id, name }) => <CheckField key={id} label={name} checked={chosen.includes(id)} onChange={(event) => onChange(event.target.checked ? [...chosen, id] : chosen.filter((other) => other !== id))} />)}
      </div>
      {error && <div className='text-sm text-destructive'>{error}</div>}
    </fieldset>
  );
}

interface MoreFieldsProps { label: string; open: boolean; children: React.ReactNode }

/** Fields most people skip. They show when asked for, or when one of them has an error. */
export function MoreFields({ label, open, children }: MoreFieldsProps) {
  const [shown, setShown] = React.useState(open);
  if (open && !shown) setShown(true);

  return shown
    ? <div className='space-y-4'>{children}</div>
    : <button type='button' className='plan-edit max-w-full text-left break-words' onClick={() => setShown(true)}>{label}</button>;
}

interface FormDialogProps {
  title: string;
  description?: string;
  submit: string;
  destructive?: boolean;
  onClose: () => void;
  onSubmit: () => Promise<void>;
  /** The server's message for each field, so the form can show it in place. */
  onErrors?: (fields: Record<string, string>) => void;
  extra?: React.ReactNode;
  children?: React.ReactNode;
}

/** A dialog around one form. It stays open, with what was typed, until the server accepts. */
export function FormDialog({ title, description, submit, destructive, onClose, onSubmit, onErrors, extra, children }: FormDialogProps) {
  const [busy, setBusy] = React.useState(false);
  const [error, setError] = React.useState<string | null>(null);

  const handle = async (event: React.FormEvent) => {
    event.preventDefault();
    setBusy(true);
    setError(null);
    onErrors?.({});
    try {
      await onSubmit();
    } catch (problem) {
      setError(problem instanceof Error ? problem.message : 'That did not work. Try again.');
      if (problem instanceof ApiError) onErrors?.(problem.fields);
      setBusy(false);
    }
  };

  return (
    <Dialog open onOpenChange={(open) => { if (!open && !busy) onClose(); }}>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>{title}</DialogTitle>
          {description && <DialogDescription>{description}</DialogDescription>}
        </DialogHeader>
        <form onSubmit={(event) => { void handle(event); }} className='space-y-4'>
          {children}
          {error && <div role='alert' className='text-sm text-destructive'>{error}</div>}
          <DialogFooter>
            {extra}
            <button type='button' className='btn' onClick={onClose} disabled={busy}>Cancel</button>
            <button type='submit' className={destructive ? 'btn border-destructive bg-destructive text-destructive-foreground hover:bg-destructive/90' : 'btn btn-primary'} disabled={busy}>{submit}</button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
}
