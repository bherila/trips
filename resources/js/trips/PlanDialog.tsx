import * as React from 'react';

import { CheckField, FormDialog, MoreFields, SelectField, TextAreaField, TextField } from './form';
import { airportCode, dayWords, endDate, loadAirports } from './legs';
import { type PlanBody, tidy } from './offline/changes';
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

/** Usually over within a day, so the times say which day it ends. */
const endsSoon = (kind: PlanKind) => kind === 'flight' || kind === 'train' || kind === 'event';

/** "America/New_York" → "New York" */
const place = (zone: string) => (zone.split('/').pop() ?? zone).replaceAll('_', ' ');

type Edge = 'start' | 'end';

function initial(plan: Plan | null, date: string, zone: string) {
  return {
    kind: plan?.kind ?? 'flight' as PlanKind,
    title: plan?.title ?? '',
    start_date: plan?.start_date ?? date,
    start_time: plan?.start_time ?? '',
    start_zone: plan?.start_zone ?? zone,
    /** Null until someone chooses: the times decide (endsSoon), or there is none. */
    end_date: plan?.end_date ?? null,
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

/** The day a plan ends when nobody has said, going by its times. */
const usualEnd = (form: Pick<ReturnType<typeof initial>, 'start_date' | 'start_time' | 'start_zone' | 'end_time' | 'end_zone'>) =>
  endDate(form.start_date, { time: form.start_time, zone: form.start_zone }, { time: form.end_time, zone: form.end_zone });

interface Props {
  plan: Plan | null;
  date: string;
  travelers: Traveler[];
  me: string | null;
  /** Where the trip is. This device's zone is only a guess for a trip somewhere else. */
  zone: string | null;
  onClose: () => void;
  /** Saves it, or keeps it on this device until there is a connection. */
  onSave: (body: PlanBody) => Promise<void>;
  onDelete: () => void;
}

export function PlanDialog({ plan, date, travelers, me, zone, onClose, onSave, onDelete }: Props) {
  const [typed, setTyped] = React.useState(() => {
    const now = initial(plan, date, zone ?? hereZone);

    return endsSoon(now.kind) && now.end_date === usualEnd(now) ? { ...now, end_date: null } : now;
  });
  const [errors, setErrors] = React.useState<Record<string, string>>({});
  /** The ends whose time zone, and day, someone wants to set themselves. */
  const [opened, setOpened] = React.useState<Record<Edge, boolean>>({ start: false, end: typed.end_date !== null });
  /** The places typed here, whose airports say the time zone. A saved plan keeps the one it has. */
  const [moved, setMoved] = React.useState<Record<Edge, boolean>>({ start: false, end: false });
  const [airports, setAirports] = React.useState<Map<string, string> | null>(null);
  // Without the list the time zones are only a guess, which the form shows and lets people change.
  React.useEffect(() => { loadAirports().then(setAirports, () => {}); }, []);

  const words = KINDS[typed.kind];
  const travels = typed.kind === 'flight' || typed.kind === 'train';
  const soon = endsSoon(typed.kind);
  const zoneOf = (edge: Edge) => {
    const code = typed.kind === 'flight' && moved[edge] ? airportCode(typed[`${edge}_place`]) : null;

    return (code === null ? undefined : airports?.get(code)) ?? typed[`${edge}_zone`];
  };
  const startZone = zoneOf('start');
  const form = { ...typed, start_zone: startZone, end_zone: travels ? zoneOf('end') : startZone };
  const usual = usualEnd(form);
  const endsOn = form.end_date ?? (soon ? usual : '');
  const chosen = form.travelers ?? (isPersonal(form.kind) && me !== null ? [me] : []);

  const set = (name: keyof typeof form) => (event: React.ChangeEvent<HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement>) => {
    const { value } = event.target;
    if (name === 'start_place') setMoved((now) => ({ ...now, start: true }));
    if (name === 'end_place') setMoved((now) => ({ ...now, end: true }));
    // A time zone someone sets stands until they change the place.
    if (name === 'start_zone') setMoved((now) => ({ ...now, start: false }));
    if (name === 'end_zone') setMoved((now) => ({ ...now, end: false }));
    setTyped((now) => ({ ...now, [name]: value }));
  };
  const open = (edge: Edge) => {
    setOpened((now) => ({ ...now, [edge]: true }));
  };
  const showStart = opened.start || 'start_zone' in errors;
  const showEnd = opened.end || 'end_date' in errors || 'end_zone' in errors;

  /** What is in the closed part of the form, so nothing in it is a surprise. */
  const filled = [
    form.confirmation && `Confirmation ${form.confirmation}`,
    words.provider !== null && form.provider,
    form.price && `${form.price} ${form.currency}`,
    form.kind === 'lodging' && (form.start_time !== '' || form.end_time !== '') && 'Times',
    form.kind === 'car' && form.end_place && `Return to ${form.end_place}`,
    form.notes && 'Notes',
  ].filter(Boolean);
  const moreErrors = ['provider', 'confirmation', 'price', 'price_cents', 'currency', 'notes', ...(plan ? ['kind'] : []), ...(form.kind === 'lodging' ? ['start_time', 'end_time', 'start_zone'] : []), ...(form.kind === 'car' ? ['end_place'] : [])].some((name) => name in errors);
  const field = (name: keyof typeof form) => ({ value: (form[name] ?? '') as string, onChange: set(name), error: errors[name] });

  const save = async () => {
    const price = toCents(form.price);
    if (Number.isNaN(price)) {
      setErrors({ price: 'Enter an amount such as 120 or 120.50.' });
      throw new Error('Check the price.');
    }
    const { price: _, travelers: __, ...rest } = form;
    // An event may have no end, but a flight or train always lands on some day.
    const lastDay = form.end_date === null && form.kind === 'event' && form.end_time === '' ? '' : endsOn;
    const body = {
      ...rest,
      price_cents: price,
      currency: price === null ? null : form.currency.trim().toUpperCase(),
      end_date: words.end === null ? null : lastDay || (form.end_time ? form.start_date : null),
      end_time: words.end === null ? null : form.end_time || null,
      end_place: words.to === null ? null : form.end_place,
      // With one traveler there is nothing to choose, and the server knows who it is.
      ...(travelers.length > 1 ? { travelers: chosen } : {}),
    };
    await onSave(tidy(body));
  };

  const kind = (
    <SelectField label='Kind' {...field('kind')}>
      {Object.entries(KINDS).map(([value, { name }]) => <option key={value} value={value}>{name}</option>)}
    </SelectField>
  );
  /** What the form worked out for one end. Pressing it shows the fields that set it. */
  const worked = (edge: Edge, text: string) => <button type='button' className='cursor-pointer text-left text-muted-foreground underline decoration-dotted underline-offset-4 hover:text-foreground' aria-label={`${text}. Change`} onClick={() => open(edge)}>{text}</button>;
  const startTime = <TextField label={`${words.start} at`} type='time' action={!showStart && worked('start', `${place(form.start_zone)} time`)} {...field('start_time')} />;
  const startZoneField = showStart && <TextField label={travels ? 'Time zone of departure' : 'Time zone'} className='col-span-2' list='time-zones' required {...field('start_zone')} />;
  const endDay = dayWords(form.start_date, endsOn);
  const endTime = words.end !== null && (
    <TextField
      label={`${words.end} at`}
      type='time'
      action={soon && !showEnd && worked('end', travels ? `${place(form.end_zone)} time, ${endDay}` : endDay.charAt(0).toUpperCase() + endDay.slice(1))}
      {...field('end_time')}
    />
  );
  const endDateField = words.end !== null && <TextField label={`${words.end} on`} type='date' className={soon && !travels ? 'col-span-2' : ''} {...field('end_date')} value={endsOn} />;
  const from = (className = '') => <TextField label={words.from} maxLength={160} className={className} placeholder={form.kind === 'flight' ? 'SFO' : undefined} {...field('start_place')} />;
  const to = words.to !== null && <TextField label={words.to} maxLength={160} placeholder={form.kind === 'flight' ? 'EWR' : undefined} {...field('end_place')} />;

  return (
    <FormDialog
      title={plan ? `Edit ${words.name.toLowerCase()}` : 'Add plan'}
      {...(plan?.follows ? { description: 'This ride moves when the flight or train moves. Changing its start time here stops that.' } : {})}
      submit={plan ? 'Save' : 'Add'}
      onClose={onClose}
      onSubmit={save}
      onErrors={setErrors}
      extra={plan && <button type='button' className='btn sm:mr-auto' onClick={onDelete}>Delete</button>}
    >
      <div className='grid grid-cols-2 gap-3'>
        {!plan && kind}
        <TextField label={words.title} required maxLength={160} placeholder={words.example} className={plan ? 'col-span-2' : ''} {...field('title')} />
        <TextField label={`${words.start} on`} type='date' required className={travels ? 'col-span-2' : ''} {...field('start_date')} />
        {travels && (
          <>
            {from()}
            {startTime}
            {startZoneField}
            {to}
            {endTime}
            {showEnd && endDateField}
            {showEnd && <TextField label='Time zone of arrival' list='time-zones' required {...field('end_zone')} />}
          </>
        )}
        {form.kind === 'lodging' && <>{endDateField}{from('col-span-2')}</>}
        {form.kind === 'car' && <>{startTime}{startZoneField}{endDateField}{endTime}{from('col-span-2')}</>}
        {form.kind === 'ride' && <>{startTime}{startZoneField}{from()}{to}</>}
        {form.kind === 'event' && <>{from()}{startTime}{endTime}{startZoneField}{showEnd && endDateField}</>}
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
                  setTyped((now) => ({ ...now, travelers: checked ? [...chosen, person.id] : chosen.filter((id) => id !== person.id) }));
                }}
              />
            ))}
          </div>
          {errors.travelers && <div className='text-sm text-destructive'>{errors.travelers}</div>}
        </fieldset>
      )}
      <MoreFields label={filled.length === 0 ? 'Confirmation, price and more' : `More: ${filled.join(' · ')}`} open={moreErrors}>
        <div className='grid grid-cols-2 gap-3'>
          {form.kind === 'lodging' && <>{startTime}{endTime}{startZoneField}</>}
          {form.kind === 'car' && to}
          <TextField label='Confirmation number' maxLength={120} autoComplete='off' {...field('confirmation')} />
          {words.provider !== null && <TextField label={words.provider} maxLength={80} {...field('provider')} />}
          <TextField label='Price' inputMode='decimal' {...field('price')} error={errors.price ?? errors.price_cents} />
          {(form.price !== '' || 'currency' in errors) && <TextField label='Currency' maxLength={3} {...field('currency')} />}
          {plan && kind}
        </div>
        <TextAreaField label='Notes' maxLength={4000} {...field('notes')} />
      </MoreFields>
    </FormDialog>
  );
}
