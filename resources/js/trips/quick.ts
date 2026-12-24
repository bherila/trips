import { journey } from './days';
import { airportCode } from './legs';
import type { PlanBody } from './offline/changes';
import type { Item, Lane } from './types';

/** A new plan that starts from one already on the trip. The rules are in docs/ITINERARY.md. */
export interface Draft {
  title: string;
  description: string;
  body: PlanBody;
  /** Whether the confirmation number is what is left to fill in. */
  confirm: boolean;
}

/** Less than this between two flights is a connection (App\Domain\Trips\Lane). */
const CONNECTION = 8 * 3_600_000;

const EMPTY = { start_time: null, end_date: null, end_time: null, confirmation: null, price_cents: null, currency: null, notes: null };

const isTravel = ({ plan }: Item) => plan.kind === 'flight' || plan.kind === 'train';
const covers = ({ plan }: Item, id: string) => plan.travelers.length === 0 || plan.travelers.includes(id);
const same = (a: string, b: string) => (airportCode(a) ?? a.trim().toLowerCase()) === (airportCode(b) ?? b.trim().toLowerCase());

/** "United 1234" → "United ", for the number of another flight. */
const airline = (title: string) => (/^(.*\D)\d+\s*$/.exec(title)?.[1] ?? '').replace(/[\s#]+$/, ' ').trimStart();

/** Someone's flights and trains, each once, in the order they leave. */
function legsOf(items: Item[], id: string): Item[] {
  return [...new Map(items.filter((item) => isTravel(item) && covers(item, id)).toReversed().map((item) => [journey(item), item])).values()].toSorted((a, b) => Date.parse(a.starts_at) - Date.parse(b.starts_at));
}

/** Where someone set out, if this flight ends the way there and they have none back. Null otherwise. */
function setOut(items: Item[], item: Item, id: string): Item | null {
  const legs = legsOf(items, id);
  const last = legs.at(-1);
  if (last === undefined || journey(last) !== journey(item)) return null;
  const oneWay = legs.every((leg, i) => {
    const before = legs[i - 1];

    return before === undefined || Date.parse(leg.starts_at) - Date.parse(before.ends_at ?? before.starts_at) < CONNECTION;
  });

  // A train taken after a flight goes back to the airport, not to where the flight left.
  const first = legs[legs.findLastIndex(({ plan }) => plan.kind !== item.plan.kind) + 1] ?? last;

  return oneWay && first.plan.start_place && item.plan.end_place && !same(first.plan.start_place, item.plan.end_place) ? first : null;
}

/** The way back from a flight or train, for those on it who have none. `lastDay` is the trip's. */
export function wayBack(items: Item[], item: Item, lanes: Lane[], lastDay: string | null): Draft | null {
  const { plan } = item;
  if (!isTravel(item) || !plan.can_edit) return null;
  const going = lanes.filter(({ id, homeward }) => !homeward && covers(item, id)).flatMap(({ id }) => {
    const first = setOut(items, item, id);

    return first === null ? [] : [{ id, first }];
  });
  const to = going[0]?.first.plan;
  if (to === undefined) return null;
  // People who met at a connection go back to different places.
  const together = going.filter(({ first }) => same(first.plan.start_place ?? '', to.start_place ?? '')).map(({ id }) => id);

  return {
    title: `Add return ${plan.kind}`,
    description: '',
    confirm: false,
    body: {
      ...EMPTY,
      kind: plan.kind,
      title: airline(plan.title),
      // Nobody has said when, unless the trip ends later.
      start_date: lastDay !== null && lastDay > (plan.end_date ?? plan.start_date) ? lastDay : '',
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
  if (me === null || !isTravel(item) || !plan.can_edit || items.some((other) => journey(other) === journey(item) && covers(other, me))) return null;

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
    },
  };
}
