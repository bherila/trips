import * as React from 'react';

import { send } from './api';
import { CheckField, FormDialog, TextField } from './form';
import type { OwnTrip, TripFields } from './types';

const blank = (traveler: string): TripFields => ({ title: '', traveler, destination: '', starts_on: '', ends_on: '', show_confirmations: false, show_prices: false });

interface TripProps { trip: TripFields | null; id: string | null; myName: string; isOwner: boolean; onClose: () => void; onSaved: () => Promise<void>; onDelete: () => void }

export function TripDialog({ trip, id, myName, isOwner, onClose, onSaved, onDelete }: TripProps) {
  const [form, setForm] = React.useState<TripFields>(() => trip ?? blank(myName.split(' ')[0] ?? ''));
  const [errors, setErrors] = React.useState<Record<string, string>>({});
  const text = (name: 'title' | 'traveler' | 'destination' | 'starts_on' | 'ends_on') => ({
    value: form[name] ?? '',
    error: errors[name],
    onChange: (event: React.ChangeEvent<HTMLInputElement>) => {
      const { value } = event.target;
      setForm((now) => ({ ...now, [name]: value }));
    },
  });

  const save = async () => {
    if (id === null) {
      const { url } = await send<{ url: string }>('POST', '/trips', form);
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
      <TextField label='Traveler' required maxLength={80} hint='The name on this trip’s column in a group trip.' {...text('traveler')} />
      <TextField label='Destination' maxLength={120} {...text('destination')} />
      <div className='grid grid-cols-2 gap-3'>
        <TextField label='First day' type='date' required {...text('starts_on')} />
        <TextField label='Last day' type='date' required min={form.starts_on} {...text('ends_on')} />
      </div>
      {isOwner && (
        <fieldset>
          <legend className='text-sm font-medium'>People who can only view this trip also see</legend>
          <CheckField label='Confirmation numbers' checked={form.show_confirmations} onChange={(event) => { const { checked } = event.target; setForm((now) => ({ ...now, show_confirmations: checked })); }} />
          <CheckField label='Prices' checked={form.show_prices} onChange={(event) => { const { checked } = event.target; setForm((now) => ({ ...now, show_prices: checked })); }} />
        </fieldset>
      )}
    </FormDialog>
  );
}

interface MergedProps { id: string | null; title: string; isOwner: boolean; myTrips: OwnTrip[]; onClose: () => void; onSaved: () => Promise<void>; onDelete: () => void }

export function MergedDialog({ id, title: before, isOwner, myTrips, onClose, onSaved, onDelete }: MergedProps) {
  const [title, setTitle] = React.useState(before);
  const [trips, setTrips] = React.useState<string[]>([]);
  const [errors, setErrors] = React.useState<Record<string, string>>({});

  const save = async () => {
    if (id === null) {
      const { url } = await send<{ url: string }>('POST', '/merged', { title, trips });
      window.location.assign(url);
      return;
    }
    await send('PUT', `/merged/${id}`, { title });
    await onSaved();
  };

  return (
    <FormDialog
      title={id === null ? 'New group trip' : 'Rename'}
      {...(id === null ? { description: 'See several people’s trips side by side. Each trip stays separate. Share it afterwards so the others can add theirs.' } : {})}
      submit={id === null ? 'Create' : 'Save'}
      onClose={onClose}
      onSubmit={save}
      onErrors={setErrors}
      extra={id !== null && isOwner && <button type='button' className='btn sm:mr-auto' onClick={onDelete}>Delete</button>}
    >
      <TextField label='Name' required maxLength={120} placeholder='Family Christmas' value={title} error={errors.title} onChange={(event) => setTitle(event.target.value)} />
      {id === null && myTrips.length > 0 && (
        <fieldset>
          <legend className='text-sm font-medium'>Your trips to include</legend>
          {myTrips.map((trip) => (
            <CheckField
              key={trip.id}
              label={`${trip.title} (${trip.traveler})`}
              checked={trips.includes(trip.id)}
              onChange={(event) => { const { checked } = event.target; setTrips((now) => (checked ? [...now, trip.id] : now.filter((other) => other !== trip.id))); }}
            />
          ))}
        </fieldset>
      )}
    </FormDialog>
  );
}
