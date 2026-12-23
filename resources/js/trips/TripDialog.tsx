import * as React from 'react';

import { send } from './api';
import { CheckField, FormDialog, TextField } from './form';
import type { TripFields } from './types';

const BLANK: TripFields = { title: '', destination: '', starts_on: '', ends_on: '', show_confirmations: false, show_prices: false };

interface TripDialogProps { trip: TripFields | null; id: string | null; myName: string; isOwner: boolean; onClose: () => void; onSaved: () => Promise<void>; onDelete: () => void }

export function TripDialog({ trip, id, myName, isOwner, onClose, onSaved, onDelete }: TripDialogProps) {
  const [form, setForm] = React.useState<TripFields>(trip ?? BLANK);
  const [traveler, setTraveler] = React.useState(myName.split(' ')[0] ?? '');
  const [errors, setErrors] = React.useState<Record<string, string>>({});
  const text = (name: 'title' | 'destination' | 'starts_on' | 'ends_on') => ({
    value: form[name] ?? '',
    error: errors[name],
    onChange: (event: React.ChangeEvent<HTMLInputElement>) => {
      const { value } = event.target;
      setForm((now) => ({ ...now, [name]: value }));
    },
  });

  const save = async () => {
    if (id === null) {
      const { url } = await send<{ url: string }>('POST', '/trips', { ...form, traveler });
      window.location.assign(url);
      return;
    }
    await send('PUT', `/trips/${id}`, form);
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
      <div className='grid grid-cols-2 gap-3'>
        <TextField label='First day' type='date' required {...text('starts_on')} />
        <TextField label='Last day' type='date' required min={form.starts_on} {...text('ends_on')} />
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
