import * as React from 'react';

import { questions, unsureHow } from './open';
import { datesOf, gist, partOf, partTone, type Stay, whereabouts, whoOf } from './parts';
import type { ItineraryData, TripPart } from './types';

interface PartsProps { data: ItineraryData; base: string; canEdit: boolean }

/** The trip at a glance: its parts, and who is on which when. Links open a part (PageActions). */
export function Parts({ data, base, canEdit }: PartsProps) {
  const { parts = [], lanes, items } = data;
  const everyone = lanes.map(({ id }) => id);
  const plans = React.useMemo(() => {
    const ids = lanes.map(({ id }) => id);

    return new Map(parts.map((part) => [part.id, items.filter(({ plan }) => partOf(plan, parts, ids)?.id === part.id)]));
  }, [items, lanes, parts]);
  const open = React.useMemo(() => questions(data), [data]);

  return (
    <>
      <section className='mt-8'>
        <div className='flex flex-wrap items-center justify-between gap-2'>
          <h2 className='text-lg font-medium'>Parts of this trip</h2>
          {canEdit && <button type='button' className='btn' data-action='add-part'>Add part</button>}
        </div>
        <ul className='mt-3 space-y-2'>
          {parts.map((part) => (
            <li key={part.id}>
              <a href={`${base}?part=${part.id}`} data-part={part.id} className={`part-card tone-${partTone(part, parts)}`}>
                <span className='flex items-baseline justify-between gap-3'>
                  <span className='part-name'>{part.name}</span>
                  <span className='part-open' aria-hidden>Open ›</span>
                </span>
                <span className='block text-sm'>{datesOf(part)}{everyone.length > 1 && ` · ${whoOf(part, lanes)}`}</span>
                <span className='mt-1 block break-words'>{gist(plans.get(part.id) ?? [])}</span>
                <Asks titles={open.filter((one) => one.part?.id === part.id).map(({ title }) => title)} />
              </a>
            </li>
          ))}
        </ul>
      </section>
      {everyone.length > 1 && <WhoIsWhere data={data} />}
    </>
  );
}

/** Most of them on one card. */
const ASKS = 3;

/** What is not decided about a part. */
function Asks({ titles }: { titles: string[] }) {
  if (titles.length === 0) return null;
  const shown = titles.slice(0, titles.length === ASKS + 1 ? ASKS + 1 : ASKS);

  return (
    <span className='mt-1 flex flex-wrap gap-1.5'>
      {shown.map((title, i) => <span key={i} className='part-ask'>Not decided: {title}</span>)}
      {titles.length > shown.length && <span className='part-ask'>and {titles.length - shown.length} more</span>}
    </span>
  );
}

/** "Feb 13" → "Feb" */
const month = (day: { day: string } | undefined) => day?.day.split(' ')[0] ?? '';

/** At most this many dates over the chart, so that they fit on a phone. */
const DATES = 11;

/** Rows of people and columns of days. SVG, because its geometry needs no inline styles. */
function WhoIsWhere({ data }: { data: ItineraryData }) {
  const { parts = [], lanes } = data;
  const chart = React.useMemo(() => whereabouts(data.parts ?? [], data.lanes, unsureHow(data)), [data]);
  if (chart === null) return null;
  const { days, people } = chart;
  const share = (count: number) => `${(count / days.length * 100).toFixed(3)}%`;
  const step = Math.ceil(days.length / DATES);
  const dates = days.map((day, at) => ({ ...day, at })).filter(({ at }) => at % step === 0);
  const used = parts.filter((part) => part.starts_on !== null);
  // Colours come back after four parts, so then a number says which it is.
  const number = (part: TripPart) => (parts.length > 4 ? used.findIndex(({ id }) => id === part.id) + 1 : null);

  return (
    <section className='mt-10'>
      <h2 className='text-lg font-medium'>Who is where</h2>
      <div className='where mt-3'>
        <span className='where-month' aria-hidden>{month(days[0])}</span>
        <svg className='h-9 w-full' aria-hidden>
          {dates.map(({ date, at, weekday, day }, i) => (
            <React.Fragment key={date}>
              {/* A new month takes the place of the weekday, since its name has no room next to the date. */}
              <text className='where-day' x={share(at + 0.5)} y={12}>{month(dates[i - 1] ?? days[0]) === month({ day }) ? weekday.slice(0, days.length > 7 ? 1 : 3) : month({ day })}</text>
              <text className='where-day' x={share(at + 0.5)} y={28}>{day.split(' ')[1]}</text>
            </React.Fragment>
          ))}
        </svg>
        {people.map(({ lane, stays, words }) => (
          <React.Fragment key={lane.id}>
            <span className='truncate'>{lane.name}</span>
            <svg className='h-5 w-full' role='img' aria-label={`${lane.name}: ${words}`}>
              <line className='where-line' x1='0' x2='100%' y1='10' y2='10' />
              {stays.map((stay) => <Bar key={stay.from} stay={stay} tone={partTone(stay.part, parts)} number={number(stay.part)} share={share} name={lane.name} />)}
            </svg>
          </React.Fragment>
        ))}
      </div>
      <ul className='mt-2 flex flex-wrap gap-x-4 gap-y-1 text-sm'>
        {used.map((part) => (
          <li key={part.id} className='flex items-center gap-1.5'>
            <svg className={`size-3.5 shrink-0 tone-${partTone(part, parts)}`} aria-hidden><rect className='where-bar' width='14' height='14' rx='4' /></svg>
            {number(part) !== null && `${number(part)}. `}{part.name}
          </li>
        ))}
        {people.some(({ stays }) => stays.some(({ unsure }) => unsure)) && (
          <li className='flex items-center gap-1.5'>
            <svg className='size-3.5 shrink-0' aria-hidden><rect className='where-bar where-unsure' x='1' y='1' width='12' height='12' rx='3' /></svg>
            Coming, not decided how
          </li>
        )}
      </ul>
    </section>
  );
}

interface BarProps { stay: Stay; tone: number; number: number | null; share: (count: number) => string; name: string }

function Bar({ stay: { part, from, days, unsure }, tone, number, share, name }: BarProps) {
  return (
    <g className={`tone-${tone}`}>
      <title>{`${name}: ${part.name}, ${datesOf(part)}${unsure ? '. Not decided how they get there' : ''}`}</title>
      <rect className={unsure ? 'where-bar where-unsure' : 'where-bar'} x={share(from)} y={unsure ? 1 : 0} width={share(days)} height={unsure ? 18 : 20} rx='5' />
      {number !== null && <text className={unsure ? 'where-number where-number-unsure' : 'where-number'} x={share(from + days / 2)} y='14'>{number}</text>}
    </g>
  );
}

interface PartHeadProps { part: TripPart; data: ItineraryData; base: string; canEdit: boolean }

/** What is above the days of one part. */
export function PartHead({ part, data: { parts = [], lanes }, base, canEdit }: PartHeadProps) {
  return (
    <div data-part-page=''>
      <a href={base} data-part='' className='no-print inline-block py-1'>‹ Whole trip</a>
      <div className={`part-card mt-2 tone-${partTone(part, parts)}`}>
        <div className='flex flex-wrap items-start justify-between gap-2'>
          <h1 className='part-name text-2xl'>{part.name}</h1>
          {canEdit && <button type='button' className='btn' data-action='edit-part' data-id={part.id}>Edit part</button>}
        </div>
        <div>{datesOf(part)}{lanes.length > 1 && ` · ${whoOf(part, lanes)}`}</div>
      </div>
    </div>
  );
}

/** What is below them. */
export function PartFoot({ part, canEdit, empty, several }: { part: TripPart; canEdit: boolean; empty: boolean; several: boolean }) {
  return (
    <div className='mt-6'>
      {empty && <p className='mb-4'>Nothing planned in {part.name} yet.</p>}
      {canEdit && (
        <>
          <button type='button' className='btn btn-primary h-auto py-1.5 text-left' data-action='add-plan' data-part={part.id} data-date={part.starts_on ?? ''}>Add plan to {part.name}</button>
          {several && <p className='no-print mt-2 text-sm'>New plans here start with this part's people.</p>}
        </>
      )}
    </div>
  );
}
