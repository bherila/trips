import { moment } from '../legs';
import { stillOpen } from '../open';
import type { Item, ItineraryData } from '../types';
import type { PlanBody } from './changes';
import type { Change } from './waiting';

/**
 * Shows a trip as it will be once what waits is sent. Only the plans themselves: rides and who is
 * there when come from the server after that.
 */

function show(id: string, body: PlanBody, names: Record<string, string>, old: Item | undefined): Item {
  const starts = moment(body.start_date, body.start_time ?? '00:00', body.start_zone);
  const ends = body.end_date === null ? null : moment(body.end_date, body.end_time ?? '00:00', body.end_zone ?? body.start_zone);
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
    },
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

