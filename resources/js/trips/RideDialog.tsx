import * as React from 'react';

import { ApiError, send } from './api';
import { FormDialog, TextField } from './form';
import type { Ride } from './types';

interface RideDialogProps { ride: Ride; base: string; me: string | null; onClose: () => void; onSaved: () => Promise<void>; /** The page is behind: someone else changed this ride. */ onStale: () => void; onDetails: (() => void) | null }

/** Who gets someone to their flight, or from it. The answer is one tap: a person, a service, public transit or nobody. */
export function RideDialog({ ride, base, me, onClose, onSaved, onStale, onDetails }: RideDialogProps) {
  const [picked, setPicked] = React.useState(ride.choice === 'driver' ? ride.driver_id ?? '' : ride.choice === 'open' ? '' : ride.choice);
  const [name, setName] = React.useState(ride.driver_name ?? '');
  const [route, setRoute] = React.useState(ride.route ?? '');
  const [errors, setErrors] = React.useState<Record<string, string>>({});
  const group = React.useId();
  const driver = ride.drivers.find(({ id }) => id === picked);
  const options = [
    ...ride.drivers.map(({ id, name: label }) => ({ value: id, label: id === me ? `${label} (you)` : label })),
    { value: 'transit', label: 'Public transit' },
    { value: 'rideshare', label: 'Rideshare or taxi' },
    { value: 'other', label: 'Someone else' },
    { value: 'none', label: 'No ride needed' },
    ...(ride.choice === 'open' ? [] : [{ value: 'open', label: 'Not decided yet' }]),
  ];

  const save = async () => {
    const answer = {
      plan_id: ride.plan_id,
      edge: ride.edge,
      ride_id: ride.ride_id,
      version: ride.version,
      choice: driver ? 'driver' : picked,
      driver_id: driver?.id ?? null,
      driver_name: picked === 'other' ? name : null,
      route: picked === 'transit' ? route : null,
    };
    try {
      await send('PUT', `${base}/rides`, answer);
    } catch (problem) {
      // Opened again, it has to show what is there now.
      if (problem instanceof ApiError && 'plan' in problem.fields) onStale();
      throw problem;
    }
    await onSaved();
  };

  return (
    <FormDialog
      title={ride.title}
      description={ride.detail}
      submit='Save'
      onClose={onClose}
      onSubmit={save}
      onErrors={setErrors}
      extra={onDetails && <button type='button' className='btn sm:mr-auto' onClick={onDetails}>Time and details</button>}
    >
      <fieldset>
        <legend className='mb-1 text-sm font-medium'>{ride.edge === 'end' ? 'How will they get from there?' : 'How will they get there?'}</legend>
        {options.map(({ value, label }) => (
          <label key={value} className='flex min-h-11 cursor-pointer items-center gap-3 rounded-md px-2 text-sm hover:bg-accent has-checked:bg-accent'>
            <input type='radio' name={group} required className='size-4 accent-primary' value={value} checked={picked === value} onChange={() => setPicked(value)} />
            {label}
          </label>
        ))}
      </fieldset>
      {picked === 'transit' && <TextField label='Line or route' maxLength={64} autoComplete='off' placeholder='AirTrain, then NJ Transit to Penn Station' hint='Optional' value={route} error={errors.route} onChange={(event) => setRoute(event.target.value)} />}
      {picked === 'other' && <TextField label='Their name' required maxLength={80} autoComplete='off' placeholder='Uncle Bob' value={name} error={errors.driver_name} onChange={(event) => setName(event.target.value)} />}
      {ride.ride_id !== null && (picked === 'none' || picked === 'open') && <div className='text-sm text-muted-foreground'>This deletes the ride and its notes.</div>}
    </FormDialog>
  );
}
