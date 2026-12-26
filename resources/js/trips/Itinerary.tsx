import { Car, Pencil, Plane, TrainFront } from 'lucide-react';
import * as React from 'react';

import { type Leg, legOf, price, route, when } from './card';
import { type Column, type Day, type Entry, isPast, joinNames, layOut, overlaps, schedule } from './days';
import { statusUrl } from './flights';
import { CheckField } from './form';
import { clock } from './legs';
import { alsoOn, type Draft, wayBack } from './quick';
import type { Item, ItineraryData, RideSlot } from './types';

interface ItineraryProps {
  data: ItineraryData;
  base: string;
  /** Which traveler the person looking is, if any. */
  me?: string | null;
  /** The trip's last day, once it has one. */
  lastDay?: string | null;
}

/** The new plans that each flight, train or drive offers to start, by its id. */
const Drafts = React.createContext<Map<string, { back: Draft | null; also: Draft | null }>>(new Map());

/** The days of a trip: a list for one traveler, columns for several. Its buttons are handled by PageActions. */
export function Itinerary({ data, base, me = null, lastDay = null }: ItineraryProps) {
  const [past, setPast] = React.useState(false);
  const [mine, setMine] = React.useState(false);
  const [hidden, setHidden] = React.useState<string[]>([]);
  const [now, setNow] = React.useState(Date.now);
  React.useEffect(() => {
    const tick = () => setNow(Date.now());
    const timer = window.setInterval(tick, 60_000);
    document.addEventListener('visibilitychange', tick);

    return () => {
      window.clearInterval(timer);
      document.removeEventListener('visibilitychange', tick);
    };
  }, []);
  const { lanes, items } = React.useMemo(() => schedule(data), [data]);
  const traveler = data.lanes.find(({ id, from, until }) => id === me && (from.on !== null || until.on !== null || from.at !== null || until.at !== null)) ?? null;
  const days = React.useMemo(() => layOut(data, {
    lanes: lanes.length > 1 ? lanes.filter(({ id }) => !hidden.includes(id)) : lanes,
    items: items.filter((item) => (past || !isPast(item, now)) && (!mine || !traveler || overlaps(item, traveler))),
  }), [data, hidden, items, lanes, mine, now, past, traveler]);
  const drafts = React.useMemo(() => new Map(data.items.map((item) => {
    const { travelers } = item.plan;
    const on = data.lanes.filter(({ id }) => travelers.length === 0 || travelers.includes(id));

    return [item.plan.id, { back: wayBack(data.items, item, data.lanes, lastDay), also: alsoOn(data.items, item, me, joinNames(on.map(({ name }) => name))) }];
  })), [data, me, lastDay]);
  if (items.length === 0) return data.only !== null && data.items.length > 0 ? <p className='mt-4 text-sm'>No plans for this traveler yet.</p> : null;
  const grid = (days[0]?.columns.flatMap(({ lanes }) => lanes).length ?? 0) > 1;

  return (
    <>
      <div role='group' aria-label='Itinerary filters' className='no-print mt-4 rounded-lg bg-card px-4 py-2 text-sm'>
        <div className='flex flex-wrap gap-x-5'>
          <CheckField label='Show past plans' checked={past} onChange={() => setPast(!past)} />
          {traveler && <CheckField label='Only while I’m there' checked={mine} onChange={() => setMine(!mine)} />}
        </div>
        {lanes.length > 1 && (
          <div role='group' aria-label='Travelers' className='flex flex-wrap items-center gap-x-4 border-t border-border'>
            <span className='font-medium'>Travelers</span>
            {lanes.map(({ id, name }) => (
              <label key={id} className='flex min-h-10 min-w-0 cursor-pointer items-center gap-2'>
                <input type='checkbox' className='size-4 shrink-0 accent-primary' checked={!hidden.includes(id)}
                  onChange={(event) => setHidden(event.target.checked ? hidden.filter((other) => other !== id) : [...hidden, id])} />
                <span className='break-words'><span className='sr-only'>Show </span>{name}</span>
              </label>
            ))}
          </div>
        )}
      </div>
      {days.length === 0 ? (
        <div role='status' className='mt-4 flex flex-wrap items-center gap-3 text-sm'>
          No plans match these filters.
          <button type='button' className='btn no-print' onClick={() => { setPast(true); setMine(false); setHidden([]); }}>Show all plans</button>
        </div>
      ) : (
        <Drafts value={drafts}>{grid ? <Grid days={days} base={base} /> : <List days={days} />}</Drafts>
      )}
    </>
  );
}

function List({ days }: { days: Day[] }) {
  return days.filter(({ entries }) => entries.length > 0).map((day) => (
    <section key={day.key} className='mt-8'>
      <h2 className='text-lg font-medium'>{day.label}</h2>
      <ul className='mt-3 space-y-3'>
        {day.entries.map((entry) => (
          <li key={entry.key} className={entry.is === 'slot' ? undefined : 'plan-card'}>
            {entry.is === 'slot' ? <Slot slot={entry.slot} named='never' /> : <Card entry={entry} />}
          </li>
        ))}
      </ul>
    </section>
  ));
}

function Grid({ days, base }: { days: Day[]; base: string }) {
  return (
    <>
      <div className='trip-grid mt-6'>
        {days.map((day, i) => (
          <React.Fragment key={day.key}>
            {(i === 0 || day.regrouped) && <Heads columns={day.columns} base={base} again={i > 0} />}
            <section className='day-block' data-lanes={day.columns.length}>
              <h2 className='day-label'>
                {day.label}
                {day.detail !== null && <span className='block text-xs font-normal text-muted-foreground'>{day.detail}</span>}
              </h2>
              {day.entries.map((entry) => <Row key={entry.key} entry={entry} columns={day.columns} />)}
              {day.entries.length === 0 && (
                <div className='lane-row'>
                  <Cells columns={day.columns} here={day.here} />
                  <div className='lane-quiet'>Nothing planned</div>
                </div>
              )}
            </section>
          </React.Fragment>
        ))}
      </div>
      <p className='no-print mt-3 hidden text-sm md:block'>A tinted column means someone in it is there.</p>
    </>
  );
}

/** Who is in each column. `again` is for the day people split up or join. */
function Heads({ columns, base, again }: { columns: Column[]; base: string; again: boolean }) {
  return (
    <div className={again ? 'lane-heads lane-heads-again' : 'lane-heads'} data-lanes={columns.length}>
      {columns.map(({ lanes, tone }, i) => {
        const details = [...new Set(lanes.map(({ detail }) => detail))];

        return (
          <div key={lanes.map(({ id }) => id).join(' ')} className={`lane-head tone-${tone}`} data-col={i + 1}>
            {lanes.map(({ id, name }, at) => (
              <React.Fragment key={id}>
                {at > 0 && (at === lanes.length - 1 ? ' and ' : ', ')}
                <a className='lane-name' href={`${base}?traveler=${id}`} data-prefetch=''>{name}</a>
              </React.Fragment>
            ))}
            {!again && details.length === 1 && <div className='lane-detail'>{details[0]}</div>}
            {!again && details.length > 1 && lanes.map(({ id, name, detail }) => <div key={id} className='lane-detail'>{name}: {detail}</div>)}
          </div>
        );
      })}
    </div>
  );
}

function Cells({ columns, here }: { columns: Column[]; here: boolean[] }) {
  return columns.map(({ lanes, tone }, i) => <div key={lanes[0]?.id} className={`lane-cell tone-${tone}`} data-col={i + 1} data-here={here[i] ?? false} />);
}

function Row({ entry, columns }: { entry: Entry; columns: Column[] }) {
  const { column, span, everyone, named, tone, who } = entry;
  const place = { 'data-col': column, 'data-span': span };

  return (
    <div className='lane-row'>
      <Cells columns={columns} here={entry.here} />
      {entry.is === 'slot' ? (
        <div className={`lane-slot tone-${tone}`} {...place}><Slot slot={entry.slot} named={named ? 'always' : 'narrow'} /></div>
      ) : (
        <div className={`plan-card ${everyone ? 'plan-everyone' : `tone-${tone}`}`} {...place}>
          <div className={named ? 'plan-who plan-who-named' : 'plan-who'}>{everyone ? 'Everyone' : who}</div>
          <Card entry={entry} />
        </div>
      )}
    </div>
  );
}

function Card({ entry }: { entry: Exclude<Entry, { is: 'slot' }> }) {
  return entry.is === 'landing' ? <Landing item={entry.item} /> : <PlanDetails item={entry.item} />;
}

/** A red-eye, or a drive through the night, on the day it arrives. Its own card, with everything about it, is on the day it leaves. */
function Landing({ item }: { item: Item }) {
  const { plan } = item;
  const zone = legOf(item)?.to.zone;
  const lands = plan.kind === 'flight' ? 'lands' : 'arrives';
  const where = plan.end_place && !plan.title.includes(plan.end_place) ? ` at ${plan.end_place}` : '';

  return (
    <>
      {plan.end_time !== null && <div className='plan-when'>{clock(plan.end_time)}{zone && ` ${zone}`}</div>}
      <div className='font-medium break-words'>{plan.title} {lands}{where}</div>
      <StatusLink title={plan.title} url={statusUrl(plan)} />
    </>
  );
}

function PlanDetails({ item }: { item: Item }) {
  const { plan, ride, version, waiting } = item;
  const leg = legOf(item);
  const times = when(item);
  const places = route(plan);
  // A ride by public transit keeps its line in the provider (App\Domain\Trips\Transfer::TRANSIT).
  const provider = plan.provider?.replace(/^Public transit(: |$)/, '');
  const { back, also } = React.use(Drafts).get(plan.id) ?? { back: null, also: null };
  const renters = plan.renter_names ?? [];
  const rented = renters.length === 0 ? null : `Rented by ${renters.join(' or ')}${renters.length > 1 ? ', not decided yet' : ''}`;
  const facts = [provider && !plan.title.includes(provider) ? provider : null, rented, plan.confirmation && `Confirmation ${plan.confirmation}`, price(plan)].filter(Boolean);

  return (
    <>
      {waiting && <div className='plan-waiting'>Waiting to be sent</div>}
      {leg === null && times !== '' && <div className='plan-when'>{times}</div>}
      <div className='font-medium break-words'>{plan.title}</div>
      {leg !== null && <LegEnds leg={leg} kind={plan.kind} />}
      {leg === null && places !== null && <div className='plan-detail'>{places}</div>}
      {facts.length > 0 && <div className='plan-detail'>{facts.join(' · ')}</div>}
      {plan.notes && <div className='plan-detail whitespace-pre-wrap break-words'>{plan.notes}</div>}
      <StatusLink title={plan.title} url={statusUrl(plan)} />
      {(also ?? back) !== null && (
        <div className='no-print flex flex-wrap gap-x-4'>
          {also !== null && <DraftButton draft={also} after={plan.title}>I'm on this {plan.kind} too</DraftButton>}
          {back !== null && <DraftButton draft={back} after={plan.title}>Add return {plan.kind}</DraftButton>}
        </div>
      )}
      {plan.can_edit && (
        <button type='button' className='icon-button' title='Edit' aria-label={`Edit ${plan.title}`} data-action={ride ? 'ride' : 'edit-plan'} data-plan={JSON.stringify(plan)} data-version={version ?? ''} data-ride={ride ? JSON.stringify(ride) : ''}>
          <Pencil className='size-4 shrink-0' aria-hidden />
        </button>
      )}
    </>
  );
}

/** Opens the plan form with what is already known. `after` tells apart the buttons of several flights. */
function DraftButton({ draft, after, children }: { draft: Draft; after: string; children: React.ReactNode }) {
  return <button type='button' className='plan-link cursor-pointer text-left' data-action='add-like' data-draft={JSON.stringify(draft)}>{children}<span className='sr-only'>: {after}</span></button>;
}

function StatusLink({ title, url }: { title: string; url: string | null }) {
  return url !== null && (
    <a className='plan-link no-print' href={url} target='_blank' rel='noopener noreferrer'>Flight status<span className='sr-only'> of {title}, on FlightStats</span></a>
  );
}

/** Where and when it leaves on the left, where and when it arrives on the right. */
function LegEnds({ leg, kind }: { leg: Leg; kind: string }) {
  const Icon = kind === 'flight' ? Plane : kind === 'train' ? TrainFront : Car;
  const end = ({ place, time, zone, day }: Leg['from']) => (
    <div className='leg-end'>
      <div className={place.length > 4 ? 'leg-place leg-place-long' : 'leg-place'}>{place}</div>
      {(time ?? day) !== null && (
        <div className='leg-time'>
          {time !== null && <span className='whitespace-nowrap'>{time}{zone !== null && <span className='leg-zone'> {zone}</span>}</span>}
          {day !== null && <span className='leg-day'>{day}</span>}
        </div>
      )}
    </div>
  );

  return (
    <div className='leg'>
      <div className='leg-ends'>
        {end(leg.from)}
        <div className='leg-way'>
          <span className='sr-only'>to</span>
          <span className='leg-line' aria-hidden><Icon className={`size-4 shrink-0 ${kind === 'flight' ? 'rotate-45' : ''}`} /></span>
          {leg.duration !== null && <span className='leg-duration'>{leg.duration}</span>}
        </div>
        {end(leg.to)}
      </div>
    </div>
  );
}

/** Where a ride could go, before or after a flight. */
/** It says whose it is always, only where there are no columns, or never. */
function Slot({ slot, named }: { slot: RideSlot; named: 'always' | 'narrow' | 'never' }) {
  const text = <span>{named !== 'never' && <span className={named === 'always' ? 'plan-who plan-who-named' : 'plan-who'}>{slot.who}: </span>}{slot.text}</span>;
  const look = slot.open ? 'ride-slot ride-slot-open' : 'ride-slot';
  if (slot.ride === null) return <div className={look}>{text}</div>;

  return (
    <button type='button' className={look} data-action='ride' data-ride={JSON.stringify(slot.ride)}>
      {text}
      {slot.open ? <span aria-hidden>+</span> : <><Pencil className='size-4 shrink-0' aria-hidden /><span className='sr-only'>Change</span></>}
    </button>
  );
}
