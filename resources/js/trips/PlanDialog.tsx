import * as React from 'react';

import { AirportField, type Suggested } from './AirportField';
import { FormDialog, MoreFields, People, SelectField, TextAreaField, TextField } from './form';
import { type Airport, airportCode, airportIn, dayWords, endDate, findAirports, isJourney, loadAirportNames, loadAirports, moment, tripAirports } from './legs';
import { type PlanBody, tidy } from './offline/changes';
import type { OpenDraft } from './OpenItemDialog';
import { peopleOf, usualPart } from './parts';
import type { Draft } from './quick';
import { KIND_NAMES, type OpenItem, type Plan, type PlanKind, type Traveler, type TripPart } from './types';

interface Words { title: string; example: string; start: string; end: string | null; from: string; to: string | null; provider: string | null }

const KINDS: Record<PlanKind, Words> = {
  flight: { title: 'Flight', example: 'United 1234', start: 'Departs', end: 'Arrives', from: 'From', to: 'To', provider: 'Airline' },
  train: { title: 'Train', example: 'Northeast Regional 171', start: 'Departs', end: 'Arrives', from: 'From', to: 'To', provider: 'Railway' },
  drive: { title: 'Name', example: 'Drive to Aspen', start: 'Leaves', end: 'Arrives', from: 'From', to: 'To', provider: 'Car' },
  lodging: { title: 'Name', example: 'Hotel or rental', start: 'Check in', end: 'Check out', from: 'Address', to: null, provider: 'Booked with' },
  car: { title: 'Car', example: 'Compact SUV', start: 'Pick up', end: 'Return', from: 'Pick-up place', to: 'Return place', provider: 'Company' },
  ride: { title: 'Ride', example: 'Pick up from the airport', start: 'Starts', end: null, from: 'From', to: 'To', provider: 'Driver or company' },
  event: { title: 'Name', example: 'Christmas Eve dinner', start: 'Starts', end: 'Ends', from: 'Place', to: null, provider: null },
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
const endsSoon = (kind: PlanKind) => isJourney(kind) || kind === 'event';

/** What a drive is called unless someone gives it a name. */
const driveName = (to: string) => (to.trim() === '' ? 'Drive' : `Drive to ${to.trim()}`).slice(0, 160);

/** "America/New_York" → "New York" */
const place = (zone: string) => (zone.split('/').pop() ?? zone).replaceAll('_', ' ');

type Edge = 'start' | 'end';

const isZone = (name: string) => {
  try {
    return new Intl.DateTimeFormat('en-US', { timeZone: name }).resolvedOptions().timeZone !== '';
  } catch {
    return false;
  }
};

/** Outside a flight, only capitals are an airport: a ride may start at the "zoo" or in "Rye". */
const surely = (text: string) => (/^\s*[a-z]{3}\s*$/i.test(text) && text !== text.toUpperCase() ? null : airportCode(text));

/** The airport whose clock an end of a plan goes by. A ride is short, so either of its ends will do. */
function airportOf({ kind, start_place, end_place }: { kind: PlanKind; start_place: string; end_place: string }, edge: Edge): string | null {
  if (kind === 'flight') return airportCode(edge === 'start' ? start_place : end_place);
  if (kind === 'drive') return surely(edge === 'start' ? start_place : end_place);
  if (edge === 'end') return null;

  return kind === 'car' ? surely(start_place) : kind === 'ride' ? surely(start_place) ?? surely(end_place) : null;
}

function initial(plan: Plan | PlanBody | null, date: string, zone: string) {
  return {
    kind: plan?.kind ?? 'flight' as PlanKind,
    // Without a name of its own, a drive takes that of a new destination.
    title: plan?.kind === 'drive' && plan.title === driveName(plan.end_place ?? '') ? '' : plan?.title ?? '',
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
    renters: plan?.renters ?? [],
    part_id: plan?.part_id ?? null,
  };
}

/** The day a plan ends when nobody has said, going by its times. */
const usualEnd = (form: Pick<ReturnType<typeof initial>, 'start_date' | 'start_time' | 'start_zone' | 'end_time' | 'end_zone'>) =>
  endDate(form.start_date, { time: form.start_time, zone: form.start_zone }, { time: form.end_time, zone: form.end_zone });

interface Props {
  plan: Plan | null;
  /** What a new plan starts from, when it is like one already there. */
  draft: Draft | null;
  date: string;
  travelers: Traveler[];
  me: string | null;
  /** The trip's plans, and the airports of this person's own flights, to suggest airports from. */
  plans: Plan[];
  recent: string[];
  /** The trip's parts, and the one a new plan is added in. */
  parts: TripPart[];
  part: TripPart | null;
  /** What was not decided until this new plan. */
  decides: OpenItem | null;
  /** Where the trip is. This device's zone is only a guess for a trip somewhere else. */
  zone: string | null;
  onClose: () => void;
  /** Saves it, or keeps it on this device until there is a connection. */
  onSave: (body: PlanBody) => Promise<void>;
  onDelete: () => void;
  /** Keeps what was typed as something not decided. Null when that cannot be. */
  onUndecided: ((typed: OpenDraft) => void) | null;
}

export function PlanDialog({ plan, draft, date, travelers, me, plans, recent, parts, part, decides, zone, onClose, onSave, onDelete, onUndecided }: Props) {
  const [typed, setTyped] = React.useState(() => {
    const like = initial(plan ?? draft?.body ?? null, date, zone ?? hereZone);
    const there = part === null ? like : { ...like, part_id: part.id, travelers: peopleOf(part, []) };
    const kind = decides?.kind ?? there.kind;
    const now = decides === null ? there : {
      ...there,
      kind,
      // A flight or train is called by its number, and a drive by where it goes.
      title: isJourney(kind) ? '' : decides.title,
      notes: decides.notes ?? '',
      travelers: decides.travelers.length > 0 ? decides.travelers : there.travelers,
    };

    return endsSoon(now.kind) && now.end_date === usualEnd(now) ? { ...now, end_date: null } : now;
  });
  const [errors, setErrors] = React.useState<Record<string, string>>({});
  /** The ends whose time zone, and day, someone wants to set themselves. */
  const [opened, setOpened] = React.useState<Record<Edge, boolean>>({ start: false, end: typed.end_date !== null });
  /** The places typed here, whose airports say the time zone. A saved plan keeps the one it has. */
  const [moved, setMoved] = React.useState<Record<Edge, boolean>>({ start: false, end: false });
  const [airports, setAirports] = React.useState<Map<string, string> | null>(null);
  const [names, setNames] = React.useState<Airport[] | null>(null);
  const looking = typed.kind === 'flight';
  const droveTo = draft?.droveTo ?? null;
  React.useEffect(() => {
    if (!looking) return;
    loadAirportNames().then((list) => {
      setNames(list);
      const from = droveTo === null ? null : airportIn(list, droveTo);
      if (from === null) return;
      setMoved((now) => ({ ...now, start: true }));
      // Not if someone was quicker.
      setTyped((now) => (now.start_place === draft?.body.start_place ? { ...now, start_place: from.code } : now));
    }, () => {});
  }, [looking, droveTo, draft]);
  // Without the list the time zones are only a guess, which the form shows and lets people change.
  React.useEffect(() => { loadAirports().then(setAirports, () => {}); }, []);

  const { start_place: startsIn, end_place: endsIn } = typed;
  const suggested = React.useMemo<Record<Edge, Suggested[]>>(() => {
    const flights = plans.filter(({ kind, id }) => kind === 'flight' && id !== plan?.id);
    // Not the airport at the other end, nor one twice.
    const at = (edge: Edge) => {
      const taken = [startsIn, endsIn].map(airportCode);
      const here = tripAirports(flights, edge).filter((code) => !taken.includes(code)).slice(0, 6);

      return [{ label: 'On this trip', codes: here }, { label: 'From your recent flights', codes: recent.filter((code) => !taken.includes(code) && !here.includes(code)).slice(0, 4) }];
    };

    return { start: at('start'), end: at('end') };
  }, [plans, plan, recent, startsIn, endsIn]);
  /** Where the trip already goes, so that a drive names a place as the others do. */
  const places = React.useMemo(() => [...new Set(plans.filter(({ kind }) => isJourney(kind)).flatMap(({ start_place, end_place }) => [start_place, end_place]))].filter((name) => name !== null && name !== ''), [plans]) as string[];
  const words = KINDS[typed.kind];
  /** Seldom changed, so it goes with the rest of what most people skip. */
  const kindKnown = plan !== null || draft !== null || (decides !== null && decides.kind !== null);
  const travels = isJourney(typed.kind);
  const drives = typed.kind === 'drive';
  const soon = endsSoon(typed.kind);
  const zoneOf = (edge: Edge) => {
    const code = moved[edge] || (typed.kind === 'ride' && moved.end) ? airportOf(typed, edge) : null;

    return (code === null ? undefined : airports?.get(code)) ?? typed[`${edge}_zone`];
  };
  const startZone = zoneOf('start');
  const form = { ...typed, start_zone: startZone, end_zone: travels ? zoneOf('end') : startZone };
  const usual = usualEnd(form);
  const endsOn = form.end_date ?? (soon ? usual : '');
  const chosen = form.travelers ?? (isPersonal(form.kind) && me !== null ? [me] : []);

  /** The part it is in unless someone says otherwise. */
  const theirPart = usualPart({ kind: form.kind, start_date: form.start_date, end_date: words.end === null ? null : endsOn || null, travelers: chosen }, parts, travelers.map(({ id }) => id));

  const set = (name: keyof typeof form) => (event: React.ChangeEvent<HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement>) => {
    let { value } = event.target;
    if (name === 'start_place') setMoved((now) => ({ ...now, start: true }));
    if (name === 'end_place') setMoved((now) => ({ ...now, end: true }));
    // A time zone someone sets stands until they change the place.
    if (name === 'start_zone') setMoved(typed.kind === 'ride' ? { start: false, end: false } : (now) => ({ ...now, start: false }));
    if (name === 'end_zone') setMoved((now) => ({ ...now, end: false }));
    // "EWR" is as good as "America/New_York", but "EST" is a time zone and an airport.
    if ((name === 'start_zone' || name === 'end_zone') && /^[A-Z]{3}$/.test(value) && !isZone(value)) value = airports?.get(value) ?? value;
    setTyped((now) => ({ ...now, [name]: value }));
  };
  const open = (edge: Edge) => {
    setOpened((now) => ({ ...now, [edge]: true }));
  };
  const showStart = opened.start || 'start_zone' in errors;
  const showEnd = opened.end || 'end_date' in errors || 'end_zone' in errors;

  /** What is in the closed part of the form, so nothing in it is a surprise. */
  const filled = [
    drives && form.title,
    draft?.confirm !== true && form.confirmation && `Confirmation ${form.confirmation}`,
    words.provider !== null && form.provider,
    form.price && `${form.price} ${form.currency}`,
    form.kind === 'lodging' && (form.start_time !== '' || form.end_time !== '') && 'Times',
    form.kind === 'car' && form.end_place && `Return to ${form.end_place}`,
    form.notes && 'Notes',
    form.part_id !== null && form.part_id !== theirPart?.id && parts.find(({ id }) => id === form.part_id)?.name,
  ].filter(Boolean);
  const moreErrors = [...(drives ? ['title'] : []), 'provider', 'confirmation', 'price', 'price_cents', 'currency', 'notes', 'part_id', ...(kindKnown ? ['kind'] : []), ...(form.kind === 'lodging' ? ['start_time', 'end_time', 'start_zone'] : []), ...(form.kind === 'car' ? ['end_place'] : [])].some((name) => name in errors);
  const field = (name: keyof typeof form) => ({ value: (form[name] ?? '') as string, onChange: set(name), error: errors[name] });

  const save = async () => {
    const price = toCents(form.price);
    if (Number.isNaN(price)) {
      setErrors({ price: 'Enter an amount such as 120 or 120.50.' });
      throw new Error('Check the price.');
    }
    const { price: _, travelers: __, renters, part_id, ...rest } = form;
    // An event may have no end, but a flight, train or drive always lands on some day.
    const lastDay = form.end_date === null && form.kind === 'event' && form.end_time === '' ? '' : endsOn;
    const body = {
      ...rest,
      title: drives && form.title.trim() === '' ? driveName(form.end_place) : form.title,
      price_cents: price,
      currency: price === null ? null : form.currency.trim().toUpperCase(),
      end_date: words.end === null ? null : lastDay || (form.end_time ? form.start_date : null),
      end_time: words.end === null ? null : form.end_time || null,
      end_place: words.to === null ? null : form.end_place,
      // With one traveler there is nothing to choose, and the server knows who it is.
      ...(travelers.length > 1 ? { travelers: chosen, renters } : {}),
      // Its days and people say so already, and still will when they change.
      ...(parts.length > 0 ? { part_id: part_id === theirPart?.id ? null : part_id } : {}),
      ...(decides === null ? {} : { decides: decides.id }),
    };
    await onSave(tidy(body));
  };

  const kind = (
    <SelectField label='Kind' {...field('kind')}>
      {Object.entries(KIND_NAMES).map(([value, name]) => <option key={value} value={value}>{name}</option>)}
    </SelectField>
  );
  /** What the form worked out for one end. Pressing it shows the fields that set it. */
  const worked = (edge: Edge, text: string) => <button type='button' className='cursor-pointer text-left text-muted-foreground underline decoration-dotted underline-offset-4 hover:text-foreground' aria-label={`${text}. Change`} onClick={() => open(edge)}>{text}</button>;
  /** The one thing to fill in when the rest is copied, so it goes first. */
  const confirms = draft?.confirm === true;
  const confirmation = <TextField label='Confirmation number' maxLength={120} autoComplete='off' {...field('confirmation')} />;
  const zoneHint = 'Or type an airport code, such as EWR.';
  const startTime = <TextField label={`${words.start} at`} type='time' action={!showStart && worked('start', `${place(form.start_zone)} time`)} {...field('start_time')} />;
  const startZoneField = showStart && <TextField label={travels ? 'Time zone of departure' : 'Time zone'} className='col-span-2' list='time-zones' hint={zoneHint} required {...field('start_zone')} />;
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
  /** What the airports have to say about one end: which it is, that there is none, or that the time zone is not its own. */
  const aboutPlace = (edge: Edge): { hint?: string; action?: React.ReactNode } => {
    const code = airportOf(form, edge);
    const theirs = code === null ? undefined : airports?.get(code);
    const zoneHere = form[`${edge}_zone`];
    // Without a date nobody can say what a clock shows.
    const at = (zoneThere: string) => moment((edge === 'start' ? form.start_date : endsOn) || form.start_date, form[`${edge}_time`] || '12:00', zoneThere);
    if (theirs !== undefined && isZone(zoneHere) && Math.abs(at(theirs) - at(zoneHere)) > 0) {
      return {
        hint: `${code} is on ${place(theirs)} time, not ${place(zoneHere)} time.`,
        action: <button type='button' className='cursor-pointer underline underline-offset-4' onClick={() => setMoved((now) => ({ ...now, [edge]: true }))}>Use {place(theirs)} time</button>,
      };
    }
    if (form.kind !== 'flight' || !moved[edge] || names === null || form[`${edge}_place`].trim().length < 3) return {};
    if (theirs !== undefined) return { hint: names.find((airport) => airport.code === code)?.name ?? '' };

    return { hint: findAirports(names, form[`${edge}_place`]).length > 0 ? 'Choose the airport, so the time zone is right.' : 'No airport found. Check the time zone.' };
  };
  const placeField = (edge: Edge, label: string, className = '') => (form.kind === 'flight'
    ? (
      <AirportField
        label={label}
        className={className}
        placeholder='Code or city'
        airports={names}
        suggested={suggested[edge]}
        value={form[`${edge}_place`]}
        error={errors[`${edge}_place`]}
        onValue={(place) => {
          setMoved((now) => ({ ...now, [edge]: true }));
          setTyped((now) => ({ ...now, [`${edge}_place`]: place }));
        }}
        {...aboutPlace(edge)}
      />
    )
    : <TextField label={label} maxLength={160} className={className} {...(drives ? { list: 'trip-places' } : {})} {...aboutPlace(edge)} {...field(`${edge}_place`)} />);
  const from = (className = '') => placeField('start', words.from, className);
  const to = words.to !== null && placeField('end', words.to);

  return (
    <FormDialog
      title={plan ? `Edit ${KIND_NAMES[form.kind].toLowerCase()}` : draft?.title ?? 'Add plan'}
      {...(draft?.description ? { description: draft.description } : {})}
      {...(plan?.follows ? { description: 'This ride moves when the flight or train moves. Changing its start time here stops that.' } : {})}
      {...(decides ? { description: `Decides “${decides.title}”${travelers.length > 1 ? ' for the people it is for' : ''}.` } : {})}
      submit={plan ? 'Save' : 'Add'}
      onClose={onClose}
      onSubmit={save}
      onErrors={setErrors}
      extra={plan
        ? <button type='button' className='btn sm:mr-auto' onClick={onDelete}>Delete</button>
        : draft === null && decides === null && onUndecided !== null && <button type='button' className='btn sm:mr-auto' onClick={() => onUndecided({ title: form.title.trim(), kind: form.kind, notes: form.notes || null, part_id: form.part_id, travelers: chosen })}>Not decided yet</button>}
    >
      <div className='grid grid-cols-2 gap-3'>
        {!kindKnown && kind}
        {!drives && <TextField label={words.title} required maxLength={160} placeholder={words.example} className={kindKnown && !confirms ? 'col-span-2' : ''} {...field('title')} />}
        {confirms && confirmation}
        <TextField label={`${words.start} on`} type='date' required className={travels && (!drives || kindKnown) ? 'col-span-2' : ''} {...field('start_date')} />
        {travels && (
          <>
            {from()}
            {startTime}
            {startZoneField}
            {to}
            {endTime}
            {showEnd && endDateField}
            {showEnd && <TextField label='Time zone of arrival' list='time-zones' hint={zoneHint} required {...field('end_zone')} />}
          </>
        )}
        {form.kind === 'lodging' && <>{endDateField}{from('col-span-2')}</>}
        {form.kind === 'car' && <>{startTime}{startZoneField}{endDateField}{endTime}{from('col-span-2')}</>}
        {form.kind === 'ride' && <>{startTime}{startZoneField}{from()}{to}</>}
        {form.kind === 'event' && <>{from()}{startTime}{endTime}{startZoneField}{showEnd && endDateField}</>}
      </div>
      <datalist id='time-zones'>{zones.map((zone) => <option key={zone} value={zone} />)}</datalist>
      {drives && <datalist id='trip-places'>{places.map((name) => <option key={name} value={name} />)}</datalist>}
      {travelers.length > 1 && (
        <People
          legend={drives ? 'Who is in the car?' : 'Who is it for?'}
          hint={chosen.length === 0 ? 'Everyone. Choose people if it is only for some.' : 'Choose nobody if it is for everyone.'}
          travelers={travelers}
          chosen={chosen}
          error={errors.travelers}
          onChange={(people) => setTyped((now) => ({ ...now, travelers: people }))}
        />
      )}
      {form.kind === 'car' && travelers.length > 1 && (
        <People
          legend='Who rents it?'
          hint='Choose more than one while it is not decided.'
          travelers={travelers}
          chosen={form.renters}
          error={errors.renters}
          onChange={(people) => setTyped((now) => ({ ...now, renters: people }))}
        />
      )}
      <MoreFields label={filled.length === 0 ? (drives ? 'Name, car, price and more' : 'Confirmation, price and more') : `More: ${filled.join(' · ')}`} open={moreErrors}>
        <div className='grid grid-cols-2 gap-3'>
          {form.kind === 'lodging' && <>{startTime}{endTime}{startZoneField}</>}
          {form.kind === 'car' && to}
          {drives && <TextField label={words.title} maxLength={160} placeholder={driveName(form.end_place)} {...field('title')} />}
          {!confirms && (!drives || form.confirmation !== '') && confirmation}
          {words.provider !== null && <TextField label={words.provider} maxLength={80} {...(drives ? { placeholder: "Mom's car" } : {})} {...field('provider')} />}
          <TextField label='Price' inputMode='decimal' {...field('price')} error={errors.price ?? errors.price_cents} />
          {(form.price !== '' || 'currency' in errors) && <TextField label='Currency' maxLength={3} {...field('currency')} />}
          {kindKnown && kind}
          {parts.length > 0 && (
            <SelectField label='Part of the trip' className='col-span-2' value={form.part_id ?? ''} error={errors.part_id} onChange={(event) => { const { value } = event.target; setTyped((now) => ({ ...now, part_id: value || null })); }}>
              <option value=''>{theirPart === null ? 'None, by its dates and people' : `${theirPart.name}, by its dates and people`}</option>
              {parts.map(({ id, name }) => <option key={id} value={id}>{name}</option>)}
            </SelectField>
          )}
        </div>
        <TextAreaField label='Notes' maxLength={4000} {...field('notes')} />
      </MoreFields>
    </FormDialog>
  );
}
