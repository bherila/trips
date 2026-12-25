import { clock, isJourney } from './legs';
import type { Item, Plan } from './types';

/** What a plan's card says about when and where it is, and what it costs. */

const weekday = (date: string) => new Date(`${date}T00:00Z`).toLocaleDateString('en-US', { timeZone: 'UTC', weekday: 'short', month: 'short', day: 'numeric' });

/** What people call a time zone at a moment, as far as the browser knows: the server has more names. */
function zoneName(at: string, zone: string): string {
  try {
    return new Intl.DateTimeFormat('en-US', { timeZone: zone, timeZoneName: 'short' }).formatToParts(Date.parse(at)).find(({ type }) => type === 'timeZoneName')?.value.replace(/^GMT(?=.)/, 'UTC') ?? '';
  } catch {
    // The server has not looked at a plan that waits, so its zone may not exist.
    return '';
  }
}

/** The names of the zones it starts and ends in. Null when they are the same, so that nobody has to read them. */
function zonesOf({ plan, zones, starts_at, ends_at }: Item): [string, string] | null {
  if (plan.end_zone === null) return null;
  const [from, to] = zones ?? [zoneName(starts_at, plan.start_zone), zoneName(ends_at ?? starts_at, plan.end_zone)];

  return from === to ? null : [from, to];
}

/** The day it ends, when that is not the day it starts. */
const laterDay = ({ start_date, end_date }: Plan) => (end_date === null || end_date === start_date ? null : weekday(end_date));

/** "8:00 AM PST to 4:25 PM EST"; zones only when they differ, dates only when the day changes. */
export function when(item: Item): string {
  const { plan } = item;
  const zones = zonesOf(item);
  const start = plan.start_time === null ? '' : [clock(plan.start_time), zones?.[0]].filter(Boolean).join(' ');
  if (plan.end_date === null) return start;
  const end = [laterDay(plan), ...(plan.end_time === null ? [] : [clock(plan.end_time), zones?.[1]])].filter(Boolean).join(' ');

  return end === '' ? start : start === '' ? `Until ${end}` : `${start} to ${end}`;
}

/** "SFO to EWR", or the one place it says. */
export function route({ start_place, end_place }: Plan): string | null {
  return [start_place, end_place].filter(Boolean).join(' to ') || null;
}

/** "1,204.50 USD" */
export function price({ price_cents, currency }: Plan): string | null {
  return price_cents === null ? null : `${(price_cents / 100).toLocaleString('en-US', { minimumFractionDigits: 2 })} ${currency ?? 'USD'}`;
}

/** One end of a flight, train or drive. */
interface LegEnd { place: string; time: string | null; zone: string | null; day: string | null }

export interface Leg { from: LegEnd; to: LegEnd; duration: string | null }

/**
 * A flight, train or drive: where and when it leaves and arrives, and how long it takes. Null when it is
 * not one, or does not say both places.
 */
export function legOf(item: Item): Leg | null {
  const { plan } = item;
  if (!isJourney(plan.kind) || !plan.start_place || !plan.end_place) return null;
  const timed = plan.start_time !== null && plan.end_time !== null && item.ends_at !== null;
  const zones = timed ? zonesOf(item) : null;
  const minutes = timed ? Math.floor((Date.parse(item.ends_at ?? '') - Date.parse(item.starts_at)) / 60_000) : 0;

  return {
    from: { place: plan.start_place, time: plan.start_time && clock(plan.start_time), zone: zones?.[0] || null, day: null },
    to: { place: plan.end_place, time: plan.end_time && clock(plan.end_time), zone: zones?.[1] || null, day: laterDay(plan) },
    duration: minutes > 0 ? [minutes >= 60 && `${Math.floor(minutes / 60)}h`, minutes % 60 > 0 && `${minutes % 60}m`].filter(Boolean).join(' ') : null,
  };
}
