import { Pencil, Plane, TrainFront } from 'lucide-react';
import * as React from 'react';

import { type Column, type Day, type Entry, layOut } from './days';
import { clock } from './legs';
import type { Item, ItineraryData, Leg, RideSlot } from './types';

interface ItineraryProps { data: ItineraryData; base: string }

/** The days of a trip: a list for one traveler, columns for several. Its buttons are handled by PageActions. */
export function Itinerary({ data, base }: ItineraryProps) {
  const days = React.useMemo(() => layOut(data), [data]);
  if (days.length === 0) return null;

  return data.only === null && data.lanes.length > 1 ? <Grid days={days} base={base} /> : <List days={days} />;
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

/** A red-eye on the day it arrives. Its own card, with everything about it, is on the day it leaves. */
function Landing({ item: { plan, leg, status } }: { item: Item }) {
  const lands = plan.kind === 'train' ? 'arrives' : 'lands';

  return (
    <>
      {plan.end_time !== null && <div className='plan-when'>{clock(plan.end_time)}{leg?.to.zone && ` ${leg.to.zone}`}</div>}
      <div className='font-medium break-words'>{plan.title} {lands}{plan.end_place && ` at ${plan.end_place}`}</div>
      <StatusLink title={plan.title} url={status} />
    </>
  );
}

function PlanDetails({ item: { plan, leg, ride, status, version, waiting } }: { item: Item }) {
  // A ride by public transit keeps its line in the provider (App\Domain\Trips\Transfer::TRANSIT).
  const provider = plan.provider?.replace(/^Public transit(: |$)/, '');
  const facts = [provider && !plan.title.includes(provider) ? provider : null, plan.confirmation && `Confirmation ${plan.confirmation}`, plan.price].filter(Boolean);

  return (
    <>
      {waiting && <div className='plan-waiting'>Waiting to be sent</div>}
      {leg === null && plan.when !== '' && <div className='plan-when'>{plan.when}</div>}
      <div className='font-medium break-words'>{plan.title}</div>
      {leg !== null && <LegEnds leg={leg} kind={plan.kind} />}
      {leg === null && plan.route && <div className='plan-detail'>{plan.route}</div>}
      {facts.length > 0 && <div className='plan-detail'>{facts.join(' · ')}</div>}
      {plan.notes && <div className='plan-detail whitespace-pre-wrap break-words'>{plan.notes}</div>}
      <StatusLink title={plan.title} url={status} />
      {plan.can_edit && (
        <button type='button' className='icon-button' title='Edit' aria-label={`Edit ${plan.title}`} data-action={ride ? 'ride' : 'edit-plan'} data-plan={JSON.stringify(plan)} data-version={version ?? ''} data-ride={ride ? JSON.stringify(ride) : ''}>
          <Pencil className='size-4 shrink-0' aria-hidden />
        </button>
      )}
    </>
  );
}

function StatusLink({ title, url }: { title: string; url: string | null }) {
  return url !== null && (
    <a className='plan-link no-print' href={url} target='_blank' rel='noopener noreferrer'>Flight status<span className='sr-only'> of {title}, on FlightStats</span></a>
  );
}

/** Where and when it leaves on the left, where and when it arrives on the right. */
function LegEnds({ leg, kind }: { leg: Leg; kind: string }) {
  const Icon = kind === 'flight' ? Plane : TrainFront;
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
