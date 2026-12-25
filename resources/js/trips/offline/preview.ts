import { clock, isJourney, moment } from '../legs';
import { stillOpen } from '../open';
import type { Item, ItineraryData, Leg } from '../types';
import type { PlanBody } from './changes';
import type { Change } from './waiting';

/**
 * Shows a trip as it will be once what waits is sent. Only the plans themselves: rides and who is
 * there when come from the server after that. It writes times as PlanPresenter and Leg do.
 */

const weekday = (date: string) => new Date(`${date}T00:00Z`).toLocaleDateString('en-US', { timeZone: 'UTC', weekday: 'short', month: 'short', day: 'numeric' });

/** What people call a time zone at a moment. */
function zoneName(at: number, zone: string): string {
  // The server has not looked at it yet, so it may be a zone that does not exist.
  if (Number.isNaN(at)) return '';

  return new Intl.DateTimeFormat('en-US', { timeZone: zone, timeZoneName: 'short' }).formatToParts(at).find(({ type }) => type === 'timeZoneName')?.value.replace('GMT', 'UTC') ?? '';
}

function show(id: string, body: PlanBody, names: Record<string, string>, old: Item | undefined): Item {
  const endZone = body.end_zone ?? body.start_zone;
  const starts = moment(body.start_date, body.start_time ?? '00:00', body.start_zone);
  const ends = body.end_date === null ? null : moment(body.end_date, body.end_time ?? '00:00', endZone);
  const timed = body.start_time !== null && body.end_time !== null && ends !== null;
  const zones = timed && zoneName(starts, body.start_zone) !== zoneName(ends, endZone) ? [` ${zoneName(starts, body.start_zone)}`, ` ${zoneName(ends, endZone)}`] : ['', ''];
  const leaves = body.start_time === null ? '' : clock(body.start_time);
  const lands = body.end_time === null ? '' : clock(body.end_time);
  const later = body.end_date !== null && body.end_date !== body.start_date ? weekday(body.end_date) : null;
  const end = body.end_date === null ? '' : `${later ?? ''} ${lands}${zones[1]}`.trim();
  const start = leaves + zones[0];
  const minutes = timed ? Math.round((ends - starts) / 60_000) : 0;
  const leg: Leg | null = isJourney(body.kind) && body.start_place !== null && body.end_place !== null
    ? {
        from: { place: body.start_place, time: leaves || null, zone: zones[0]?.trim() || null, day: null },
        to: { place: body.end_place, time: lands || null, zone: zones[1]?.trim() || null, day: later },
        duration: minutes > 0 ? `${minutes >= 60 ? `${Math.floor(minutes / 60)}h ` : ''}${minutes % 60 === 0 ? '' : `${minutes % 60}m`}`.trim() : null,
      }
    : null;
  const renters = body.kind === 'car' ? (body.renters ?? old?.plan.renters ?? []).filter((id) => id in names) : [];
  const travelers = body.travelers ?? old?.plan.travelers ?? [];

  return {
    plan: {
      ...body,
      id,
      travelers: travelers.filter((traveler) => traveler in names),
      renters,
      part_id: body.part_id === undefined ? old?.plan.part_id ?? null : body.part_id,
      renter_names: renters.map((renter) => names[renter] ?? ''),
      follows: old?.plan.follows ?? false,
      can_edit: true,
      when: end === '' ? start : start === '' ? `Until ${end}` : `${start} to ${end}`,
      route: [body.start_place, body.end_place].filter(Boolean).join(' to ') || null,
      price: body.price_cents === null ? null : `${(body.price_cents / 100).toLocaleString('en-US', { minimumFractionDigits: 2 })} ${body.currency}`,
    },
    leg,
    // Known until something it is taken from changes.
    flight: old?.plan.kind === body.kind && old.plan.title === body.title && old.plan.provider === body.provider ? old.flight : null,
    status: null,
    // Its plan is on this device, so it opens as a plan and not as a ride.
    ride: null,
    version: old?.version ?? null,
    waiting: true,
    starts_at: iso(starts, body.start_date),
    ends_at: ends === null ? null : iso(ends, body.end_date ?? body.start_date),
  };
}

const iso = (at: number, date: string) => new Date(Number.isNaN(at) ? Date.parse(`${date}T00:00Z`) : at).toISOString();

export function preview(data: ItineraryData, trip: string, changes: Change[]): ItineraryData {
  const ours = changes.filter((change) => change.trip === trip && change.what.is !== 'comment');
  if (ours.length === 0) return data;
  const names = Object.fromEntries(data.lanes.map(({ id, name }) => [id, name]));
  const items = new Map(data.items.map((item) => [item.plan.id, item]));
  const everyone = data.lanes.map(({ id }) => id);
  let open = data.open_items ?? [];
  for (const { id, what } of ours) {
    if (what.is === 'add' && what.body.decides !== undefined) open = stillOpen(open, what.body.decides, what.body.travelers ?? [], data.parts ?? [], everyone);
    if (what.is === 'delete') items.delete(id);
    else if (what.is !== 'comment') items.set(id, show(id, what.body, names, items.get(id)));
  }

  return {
    ...data,
    open_items: open,
    items: [...items.values()].toSorted((a, b) => (a.starts_at < b.starts_at ? -1 : a.starts_at > b.starts_at ? 1 : 0)),
    slots: data.slots.filter(({ plan_id }) => items.has(plan_id)),
  };
}

