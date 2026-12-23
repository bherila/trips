import * as React from 'react';

import { send } from './api';
import { CheckField, FormDialog, MoreFields, SelectField, TextAreaField, TextField } from './form';
import type { Plan, PlanKind, Traveler } from './types';

interface Words { name: string; title: string; example: string; start: string; end: string | null; from: string; to: string | null; provider: string | null }

const KINDS: Record<PlanKind, Words> = {
  flight: { name: 'Flight', title: 'Flight', example: 'United 1234', start: 'Departs', end: 'Arrives', from: 'From', to: 'To', provider: 'Airline' },
  train: { name: 'Train', title: 'Train', example: 'Northeast Regional 171', start: 'Departs', end: 'Arrives', from: 'From', to: 'To', provider: 'Railway' },
  lodging: { name: 'Place to stay', title: 'Name', example: 'Hotel or rental', start: 'Check in', end: 'Check out', from: 'Address', to: null, provider: 'Booked with' },
  car: { name: 'Rental car', title: 'Car', example: 'Compact SUV', start: 'Pick up', end: 'Return', from: 'Pick-up place', to: 'Return place', provider: 'Company' },
  ride: { name: 'Ride', title: 'Ride', example: 'Pick up from the airport', start: 'Starts', end: null, from: 'From', to: 'To', provider: 'Driver or company' },
  event: { name: 'Event', title: 'Name', example: 'Christmas Eve dinner', start: 'Starts', end: 'Ends', from: 'Place', to: null, provider: null },
};

const hereZone = Intl.DateTimeFormat().resolvedOptions().timeZone;
const zones: string[] = typeof Intl.supportedValuesOf === 'function' ? Intl.supportedValuesOf('timeZone') : [];

/** "120", "$1,204.50" → cents. Null when empty, NaN when it is not a price. */
export function toCents(text: string): number | null {
  const clean = text.trim().replace(/^\$/, '').replace(/,/g, '');
  if (clean === '') return null;

  return /^\d+(\.\d{1,2})?$/.test(clean) ? Math.round(Number(clean) * 100) : Number.NaN;
}

/** Someone's seat, not something the group does (PlanKind::isPersonal). */
const isPersonal = (kind: PlanKind) => kind !== 'lodging' && kind !== 'event';

/** "America/New_York" → "New York" */
const place = (zone: string) => (zone.split('/').pop() ?? zone).replaceAll('_', ' ');

function initial(plan: Plan | null, date: string, zone: string) {
  return {
    kind: plan?.kind ?? 'flight' as PlanKind,
    title: plan?.title ?? '',
    start_date: plan?.start_date ?? date,
    start_time: plan?.start_time ?? '',
    start_zone: plan?.start_zone ?? zone,
    end_date: plan ? plan.end_date ?? '' : date,
    end_time: plan?.end_time ?? '',
    end_zone: plan?.end_zone ?? plan?.start_zone ?? zone,
    start_place: plan?.start_place ?? '',
    end_place: plan?.end_place ?? '',
    provider: plan?.provider ?? '',
    confirmation: plan?.confirmation ?? '',
    price: plan?.price_cents == null ? '' : (plan.price_cents / 100).toFixed(2),
    currency: plan?.currency ?? 'USD',
    notes: plan?.notes ?? '',
    /** Null until someone chooses: the usual people for the kind. */
    travelers: plan?.travelers ?? null,
  };
}

interface Props {
  plan: Plan | null;
  base: string;
  date: string;
  travelers: Traveler[];
  me: string | null;
  /** Where the trip is. This device's zone is only a guess for a trip somewhere else. */
  zone: string | null;
  onClose: () => void;
  onSaved: () => Promise<void>;
  onDelete: () => void;
}

export function PlanDialog({ plan, base, date, travelers, me, zone, onClose, onSaved, onDelete }: Props) {
  const [form, setForm] = React.useState(() => initial(plan, date, zone ?? hereZone));
  const [errors, setErrors] = React.useState<Record<string, string>>({});
  const words = KINDS[form.kind];
  const travels = form.kind === 'flight' || form.kind === 'train';
  const chosen = form.travelers ?? (isPersonal(form.kind) && me !== null ? [me] : []);
  const set = (name: keyof typeof form) => (event: React.ChangeEvent<HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement>) => {
    const { value } = event.target;
    setForm((now) => ({
      ...now,
      [name]: value,
      // Most flights land the day they leave: fill the end date in until someone sets it.
      ...(name === 'start_date' && travels && (now.end_date === '' || now.end_date === now.start_date) ? { end_date: value } : {}),
    }));
  };
  const hasMore = [form.provider, form.confirmation, form.price, form.notes].some((value) => value !== '');
  const moreErrors = ['provider', 'confirmation', 'price', 'price_cents', 'currency', 'notes', ...(travels ? [] : ['start_zone'])].some((name) => name in errors);
  const [startsWithMore] = React.useState(hasMore);
  const field = (name: keyof typeof form) => ({ value: form[name] as string, onChange: set(name), error: errors[name] });

  const save = async () => {
    const price = toCents(form.price);
    if (Number.isNaN(price)) {
      setErrors({ price: 'Enter an amount such as 120 or 120.50.' });
      throw new Error('Check the price.');
    }
    const { price: _, travelers: __, ...rest } = form;
    const body = {
      ...rest,
      price_cents: price,
      currency: price === null ? null : form.currency.trim().toUpperCase(),
      end_date: words.end === null ? null : form.end_date || (form.end_time ? form.start_date : null),
      end_time: words.end === null ? null : form.end_time || null,
      end_zone: travels ? form.end_zone : form.start_zone,
      end_place: words.to === null ? null : form.end_place,
      // With one traveler there is nothing to choose, and the server knows who it is.
      ...(travelers.length > 1 ? { travelers: chosen } : {}),
    };
    await send(plan ? 'PUT' : 'POST', plan ? `/plans/${plan.id}` : `${base}/plans`, body);
    await onSaved();
  };

  return (
    <FormDialog
      title={plan ? 'Edit plan' : 'Add plan'}
      {...(plan?.follows ? { description: 'This ride moves when the flight or train moves. Changing its start time here stops that.' } : {})}
      submit={plan ? 'Save' : 'Add'}
      onClose={onClose}
      onSubmit={save}
      onErrors={setErrors}
      extra={plan && <button type='button' className='btn sm:mr-auto' onClick={onDelete}>Delete</button>}
    >
      <SelectField label='Kind' {...field('kind')}>
        {Object.entries(KINDS).map(([value, { name }]) => <option key={value} value={value}>{name}</option>)}
      </SelectField>
      <TextField label={words.title} required maxLength={160} placeholder={words.example} {...field('title')} />
      <div className='grid grid-cols-2 gap-3'>
        <TextField label={`${words.start} on`} type='date' required {...field('start_date')} />
        <TextField label='Time' type='time' hint={travels ? undefined : `${place(form.start_zone)} time`} {...field('start_time')} />
        <TextField label={words.from} maxLength={160} className={travels || words.to !== null ? '' : 'col-span-2'} {...field('start_place')} />
        {travels && <TextField label='Time zone there' list='time-zones' required {...field('start_zone')} />}
        {!travels && words.to !== null && <TextField label={words.to} maxLength={160} {...field('end_place')} />}
        {words.end !== null && (
          <>
            <TextField label={`${words.end} on`} type='date' {...field('end_date')} />
            <TextField label='Time' type='time' {...field('end_time')} />
          </>
        )}
        {travels && (
          <>
            <TextField label='To' maxLength={160} {...field('end_place')} />
            <TextField label='Time zone there' list='time-zones' required {...field('end_zone')} />
          </>
        )}
      </div>
      <datalist id='time-zones'>{zones.map((zone) => <option key={zone} value={zone} />)}</datalist>
      {travelers.length > 1 && (
        <fieldset>
          <legend className='text-sm font-medium'>Who is it for?</legend>
          <div className='text-sm text-muted-foreground'>{chosen.length === 0 ? 'Everyone. Choose people if it is only for some.' : 'Choose nobody if it is for everyone.'}</div>
          <div className='flex flex-wrap gap-x-5'>
            {travelers.map((person) => (
              <CheckField
                key={person.id}
                label={person.name}
                checked={chosen.includes(person.id)}
                onChange={(event) => {
                  const { checked } = event.target;
                  setForm((now) => ({ ...now, travelers: checked ? [...chosen, person.id] : chosen.filter((id) => id !== person.id) }));
                }}
              />
            ))}
          </div>
          {errors.travelers && <div className='text-sm text-destructive'>{errors.travelers}</div>}
        </fieldset>
      )}
      <MoreFields label='Add confirmation, price or notes' open={startsWithMore || moreErrors}>
        <div className='grid grid-cols-2 gap-3'>
          {words.provider !== null && <TextField label={words.provider} maxLength={80} {...field('provider')} />}
          <TextField label='Confirmation number' maxLength={120} autoComplete='off' {...field('confirmation')} />
          <TextField label='Price' inputMode='decimal' {...field('price')} error={errors.price ?? errors.price_cents} />
          <TextField label='Currency' maxLength={3} {...field('currency')} />
          {!travels && <TextField label='Time zone' list='time-zones' required {...field('start_zone')} />}
        </div>
        <TextAreaField label='Notes' maxLength={4000} {...field('notes')} />
      </MoreFields>
    </FormDialog>
  );
}
