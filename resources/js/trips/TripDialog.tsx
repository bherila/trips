import * as React from 'react';

import { send } from './api';
import { CheckField, FormDialog, TextField } from './form';
import type { TripFields, TripProps } from './types';

const BLANK: TripFields = { title: '', destination: '', starts_on: null, ends_on: null, show_confirmations: false, show_prices: false };

interface TripDialogProps { trip: TripFields | null; days: TripProps['days'] | null; id: string | null; myName: string; isOwner: boolean; onClose: () => void; onSaved: () => Promise<void>; onDelete: () => void }

export function TripDialog({ trip, days, id, myName, isOwner, onClose, onSaved, onDelete }: TripDialogProps) {
  const [form, setForm] = React.useState<TripFields>(trip ?? BLANK);
  const [traveler, setTraveler] = React.useState(myName.split(' ')[0] ?? '');
  const [errors, setErrors] = React.useState<Record<string, string>>({});
  const [byHand, setByHand] = React.useState(form.starts_on !== null);
  const text = (name: 'title' | 'destination' | 'starts_on' | 'ends_on') => ({
    value: form[name] ?? '',
    error: errors[name],
    onChange: (event: React.ChangeEvent<HTMLInputElement>) => {
      const { value } = event.target;
      setForm((now) => ({ ...now, [name]: value }));
    },
  });

  const choose = (event: React.ChangeEvent<HTMLInputElement>) => {
    setByHand(event.target.checked);
    // Start from the days the trip has now.
    setForm((now) => ({ ...now, starts_on: now.starts_on ?? days?.first ?? null, ends_on: now.ends_on ?? days?.last ?? null }));
  };

  const save = async () => {
    const body = byHand ? form : { ...form, starts_on: null, ends_on: null };
    if (id === null) {
      const { url } = await send<{ url: string }>('POST', '/trips', { ...body, traveler });
      window.location.assign(url);
      return;
    }
    await send('PUT', `/trips/${id}`, body);
    await onSaved();
  };

  return (
    <FormDialog
      title={id === null ? 'New trip' : 'Edit trip'}
      submit={id === null ? 'Create trip' : 'Save'}
      onClose={onClose}
      onSubmit={save}
      onErrors={setErrors}
      extra={id !== null && isOwner && <button type='button' className='btn sm:mr-auto' onClick={onDelete}>Delete trip</button>}
    >
      <TextField label='Trip name' required maxLength={120} placeholder='Christmas in New Jersey' {...text('title')} />
      {id === null && <TextField label='Your name on the trip' maxLength={80} hint='Leave it empty if you are not going. You can add other travelers next.' value={traveler} error={errors.traveler} onChange={(event) => setTraveler(event.target.value)} />}
      <TextField label='Destination' maxLength={120} {...text('destination')} />
      <div>
        <CheckField label='Set the dates myself' checked={byHand} onChange={choose} />
        {byHand
          ? (
            <div className='mt-1 grid grid-cols-2 gap-3'>
              <TextField label='First day' type='date' required {...text('starts_on')} />
              <TextField label='Last day' type='date' required min={form.starts_on ?? undefined} {...text('ends_on')} />
            </div>
          )
          : <div className='text-sm text-muted-foreground'>The trip runs from its first plan to its last.</div>}
      </div>
      {isOwner && id !== null && (
        <fieldset>
          <legend className='text-sm font-medium'>People who can only view this trip also see</legend>
          <CheckField label='Confirmation numbers' checked={form.show_confirmations} onChange={(event) => { const { checked } = event.target; setForm((now) => ({ ...now, show_confirmations: checked })); }} />
          <CheckField label='Prices' checked={form.show_prices} onChange={(event) => { const { checked } = event.target; setForm((now) => ({ ...now, show_prices: checked })); }} />
        </fieldset>
      )}
    </FormDialog>
  );
}
