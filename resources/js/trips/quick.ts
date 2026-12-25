import { journey } from './days';
import { airportCode, isJourney } from './legs';
import type { PlanBody } from './offline/changes';
import type { Item, Lane } from './types';

/** A new plan that starts from one already on the trip. The rules are in docs/ITINERARY.md. */
export interface Draft {
  title: string;
  description: string;
  body: PlanBody;
  /** Where they drove after the flight, if its airport is a better one to leave from than where they landed. */
  droveTo?: string | null;
  /** Whether the confirmation number is what is left to fill in. */
  confirm: boolean;
}

/** Less than this between two flights is a connection (App\Domain\Trips\Lane). */
const CONNECTION = 8 * 3_600_000;

const EMPTY = { start_time: null, end_date: null, end_time: null, confirmation: null, price_cents: null, currency: null, notes: null };

const covers = ({ plan }: Item, id: string) => plan.travelers.length === 0 || plan.travelers.includes(id);
const same = (a: string, b: string) => (airportCode(a) ?? a.trim().toLowerCase()) === (airportCode(b) ?? b.trim().toLowerCase());

/** "United 1234" → "United ", for the number of another flight. */
const airline = (title: string) => (/^(.*\D)\d+\s*$/.exec(title)?.[1] ?? '').replace(/[\s#]+$/, ' ').trimStart();

/** Someone's flights, trains and drives, each once, in the order they leave. */
function legsOf(items: Item[], id: string): Item[] {
  return [...new Map(items.filter((item) => isJourney(item.plan.kind) && covers(item, id)).toReversed().map((item) => [journey(item), item])).values()].toSorted((a, b) => Date.parse(a.starts_at) - Date.parse(b.starts_at));
}

/**
 * Where someone set out, and where they are now, if this ends the way there and they have none back.
 * Driving on afterwards is not the way back: they then leave from where the last drive took them.
 */
function wayThere(items: Item[], item: Item, id: string): { first: Item; last: Item } | null {
  const legs = legsOf(items, id);
  const at = legs.findIndex((leg) => journey(leg) === journey(item));
  const [there, after] = [legs.slice(0, at + 1), legs.slice(at + 1)];
  if (at < 0 || (item.plan.kind === 'drive' ? after.length > 0 : after.some(({ plan }) => plan.kind !== 'drive'))) return null;
  const oneWay = there.every((leg, i) => {
    const before = there[i - 1];

    return before === undefined || Date.parse(leg.starts_at) - Date.parse(before.ends_at ?? before.starts_at) < CONNECTION;
  });
  // A train taken after a flight goes back to the airport, not to where the flight left.
  const first = there[there.findLastIndex(({ plan }) => plan.kind !== item.plan.kind) + 1] ?? item;
  const on: Item[] = [];
  for (const drive of after) {
    // Out for the day and back is no way on.
    const back = on.findIndex(({ plan }) => same(plan.start_place ?? '', drive.plan.end_place ?? ''));
    if (back >= 0) on.splice(back);
    else on.push(drive);
  }
  const last = on.at(-1) ?? item;
  const [home, here] = [first.plan.start_place, item.plan.end_place];

  return oneWay && home && here && !same(home, here) && !same(home, last.plan.end_place ?? here) ? { first, last } : null;
}

/** The way back from a flight, train or drive, for those on it who have none. `lastDay` is the trip's. */
export function wayBack(items: Item[], item: Item, lanes: Lane[], lastDay: string | null): Draft | null {
  const { plan } = item;
  if (!isJourney(plan.kind) || !plan.can_edit) return null;
  const going = lanes.filter(({ id, homeward }) => !homeward && covers(item, id)).flatMap(({ id }) => {
    const way = wayThere(items, item, id);

    return way === null ? [] : [{ id, ...way }];
  });
  const lead = going[0];
  if (lead === undefined) return null;
  const [to, last] = [lead.first.plan, lead.last.plan];
  // People who met at a connection go back to different places, and those who drove elsewhere from another.
  const together = going.filter(({ first, last: theirs }) => same(first.plan.start_place ?? '', to.start_place ?? '') && same(theirs.plan.end_place ?? '', last.end_place ?? '')).map(({ id }) => id);

  return {
    title: `Add return ${plan.kind}`,
    description: '',
    confirm: false,
    droveTo: plan.kind === 'flight' && last.id !== plan.id ? last.end_place : null,
    body: {
      ...EMPTY,
      kind: plan.kind,
      title: plan.kind === 'drive' ? '' : airline(plan.title),
      // Nobody has said when, unless the trip ends later.
      start_date: lastDay !== null && lastDay > (last.end_date ?? last.start_date) ? lastDay : '',
      start_zone: plan.end_zone ?? plan.start_zone,
      end_zone: to.start_zone,
      start_place: plan.end_place,
      end_place: to.start_place,
      provider: plan.provider,
      travelers: together.length === lanes.length ? plan.travelers : together,
    },
  };
}

/** The same flight or train for someone who booked it separately and is not on it yet. `whose` names the people on it. */
export function alsoOn(items: Item[], item: Item, me: string | null, whose: string): Draft | null {
  const { plan } = item;
  if (me === null || plan.kind === 'drive' || !isJourney(plan.kind) || !plan.can_edit || items.some((other) => journey(other) === journey(item) && covers(other, me))) return null;

  return {
    title: `Add your ${plan.kind}`,
    description: `Copied from ${whose}'s booking. Add your own confirmation number.`,
    confirm: true,
    body: {
      ...EMPTY,
      kind: plan.kind,
      title: plan.title,
      start_date: plan.start_date,
      start_time: plan.start_time,
      start_zone: plan.start_zone,
      end_date: plan.end_date,
      end_time: plan.end_time,
      end_zone: plan.end_zone,
      start_place: plan.start_place,
      end_place: plan.end_place,
      provider: plan.provider,
      travelers: [me],
      part_id: plan.part_id ?? null,
    },
  };
}
