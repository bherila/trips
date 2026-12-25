import * as React from 'react';

import { send } from './api';
import { FormDialog, People, SelectField, TextAreaField, TextField } from './form';
import { KIND_NAMES, type OpenItem, type Traveler, type TripPart } from './types';

/** What a new one starts from: what someone had typed in the plan's form. */
export type OpenDraft = Omit<OpenItem, 'id'>;

interface OpenItemDialogProps { item: OpenItem | null; draft: OpenDraft | null; base: string; travelers: Traveler[]; parts: TripPart[]; onClose: () => void; onSaved: () => Promise<void>; onRemove: () => void }

/** Adds or changes something nobody has decided yet. */
export function OpenItemDialog({ item, draft, base, travelers, parts, onClose, onSaved, onRemove }: OpenItemDialogProps) {
  const [form, setForm] = React.useState(() => {
    const from = item ?? draft;

    return { title: from?.title ?? '', kind: from?.kind ?? '', notes: from?.notes ?? '', part_id: from?.part_id ?? '', travelers: from?.travelers ?? [] };
  });
  const [errors, setErrors] = React.useState<Record<string, string>>({});
  const field = (name: 'title' | 'kind' | 'notes' | 'part_id') => ({
    value: form[name],
    error: errors[name],
    onChange: (event: React.ChangeEvent<HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement>) => {
      const { value } = event.target;
      setForm((now) => ({ ...now, [name]: value }));
    },
  });
  const on = parts.find(({ id }) => id === form.part_id);

  const save = async () => {
    const body = { ...form, kind: form.kind || null, notes: form.notes || null, part_id: form.part_id || null };
    if (item === null) await send('POST', `${base}/open-items`, body);
    else await send('PUT', `/open-items/${item.id}`, body);
    await onSaved();
  };

  return (
    <FormDialog
      title='Not decided yet'
      description='It needs no date. Once you know, press Decide to make it a plan.'
      submit={item ? 'Save' : 'Add'}
      onClose={onClose}
      onSubmit={save}
      onErrors={setErrors}
      extra={item && <button type='button' className='btn sm:mr-auto' onClick={onRemove}>Remove</button>}
    >
      <TextField label='What is it?' required maxLength={160} placeholder='Airbnb in Salt Lake City' {...field('title')} />
      <div className='grid grid-cols-2 gap-3'>
        <SelectField label='Kind of plan' className={parts.length > 0 ? '' : 'col-span-2'} {...field('kind')}>
          <option value=''>Not sure</option>
          {Object.entries(KIND_NAMES).map(([value, name]) => <option key={value} value={value}>{name}</option>)}
        </SelectField>
        {parts.length > 0 && (
          <SelectField label='Part of the trip' {...field('part_id')}>
            <option value=''>None</option>
            {parts.map(({ id, name }) => <option key={id} value={id}>{name}</option>)}
          </SelectField>
        )}
      </div>
      {travelers.length > 1 && (
        <People
          legend='Who is it for?'
          hint={form.travelers.length > 0 ? 'Choose nobody if it is for everyone.' : on === undefined || on.travelers.length === 0 ? 'Everyone. Choose people if it is only for some.' : `Everyone on ${on.name}. Choose people if it is only for some.`}
          travelers={travelers}
          chosen={form.travelers}
          error={errors.travelers}
          onChange={(people) => setForm((now) => ({ ...now, travelers: people }))}
        />
      )}
      <TextAreaField label='Notes' maxLength={1000} placeholder='The options, or what it depends on' {...field('notes')} />
    </FormDialog>
  );
}
