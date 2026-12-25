import * as React from 'react';

import { send } from './api';
import { FormDialog, People, TextField } from './form';
import type { Traveler, TripPart } from './types';

interface PartDialogProps { part: TripPart | null; base: string; travelers: Traveler[]; onClose: () => void; onSaved: () => Promise<void>; onRemove: () => void }

/** Adds or changes a part of the trip. Everything but its name can wait. */
export function PartDialog({ part, base, travelers, onClose, onSaved, onRemove }: PartDialogProps) {
  const [form, setForm] = React.useState({ name: part?.name ?? '', starts_on: part?.starts_on ?? '', ends_on: part?.ends_on ?? '', travelers: part?.travelers ?? [] });
  const [errors, setErrors] = React.useState<Record<string, string>>({});
  const field = (name: 'name' | 'starts_on' | 'ends_on') => ({
    value: form[name],
    error: errors[name],
    onChange: (event: React.ChangeEvent<HTMLInputElement>) => {
      const { value } = event.target;
      setForm((now) => ({ ...now, [name]: value }));
    },
  });

  const save = async () => {
    const body = { ...form, starts_on: form.starts_on || null, ends_on: form.ends_on || null };
    if (part === null) await send('POST', `${base}/parts`, body);
    else await send('PUT', `/parts/${part.id}`, body);
    await onSaved();
  };

  return (
    <FormDialog
      title={part ? 'Edit part' : 'Add part'}
      description='A stretch of the trip, such as a city or a drive. Plans go into it by their dates and people.'
      submit={part ? 'Save' : 'Add'}
      onClose={onClose}
      onSubmit={save}
      onErrors={setErrors}
      extra={part && <button type='button' className='btn sm:mr-auto' onClick={onRemove}>Remove part</button>}
    >
      <TextField label='Name' required maxLength={60} placeholder='Aspen' {...field('name')} />
      <div>
        <div className='grid grid-cols-2 gap-3'>
          <TextField label='First day' type='date' required={form.ends_on !== ''} {...field('starts_on')} />
          <TextField label='Last day' type='date' required={form.starts_on !== ''} min={form.starts_on || undefined} {...field('ends_on')} />
        </div>
        <div className='mt-1 text-sm text-muted-foreground'>Leave both empty if you don't know yet. The day people move on can be in both parts.</div>
      </div>
      {travelers.length > 1 && (
        <People
          legend='Who is there?'
          hint={form.travelers.length === 0 ? 'Everyone. Choose people if it is only for some.' : 'Choose nobody if it is for everyone.'}
          travelers={travelers}
          chosen={form.travelers}
          error={errors.travelers}
          onChange={(people) => setForm((now) => ({ ...now, travelers: people }))}
        />
      )}
    </FormDialog>
  );
}
