import { isJourney } from './legs';
import { partOf, peopleOf } from './parts';
import type { Item, ItineraryData, OpenItem, Plan, TripPart } from './types';

/** What nobody has decided yet. The rules are in docs/ITINERARY.md: change both together. */

/** One thing that is not decided: an item someone added, or a rental car with several names on it. */
export interface Question {
  key: string;
  title: string;
  notes: string | null;
  /** Whose it is, by id. */
  people: string[];
  /** The part of the trip it is about. */
  part: TripPart | null;
  item: OpenItem | null;
  car: Item | null;
}

type About = Pick<OpenItem, 'travelers' | 'part_id'>;

/** Whose it is: those named, or else the people of its part, or else everyone. */
export function whose({ travelers, part_id: id }: About, parts: TripPart[], everyone: string[]): string[] {
  if (travelers.length > 0) return travelers;
  const part = parts.find((one) => one.id === id);

  return part === undefined ? everyone : peopleOf(part, everyone);
}

/** What is still open for whom once a plan for these people settles one of them. As OpenItems::settle on the server. */
export function stillOpen(items: OpenItem[], settled: string, on: string[], parts: TripPart[], everyone: string[]): OpenItem[] {
  return items.flatMap((item) => {
    if (item.id !== settled) return [item];
    const left = on.length === 0 ? [] : whose(item, parts, everyone).filter((id) => !on.includes(id));

    return left.length === 0 ? [] : [{ ...item, travelers: left }];
  });
}

/** Everything that is open on the trip. */
export function questions({ lanes, parts = [], items, open_items: open = [] }: ItineraryData): Question[] {
  const everyone = lanes.map(({ id }) => id);

  return [
    ...open.map((item) => ({ key: item.id, title: item.title, notes: item.notes, people: whose(item, parts, everyone), part: parts.find(({ id }) => id === item.part_id) ?? null, item, car: null })),
    ...items.filter(({ plan }) => plan.kind === 'car' && (plan.renter_names ?? []).length > 1).map((car) => ({
      key: car.plan.id,
      title: `${(car.plan.renter_names ?? []).join(' or ')} rents the car`,
      notes: car.plan.title,
      people: car.plan.travelers.length === 0 ? everyone : car.plan.travelers,
      part: partOf(car.plan, parts, everyone),
      item: null,
      car,
    })),
  ];
}

/** The ones to list on this page. The whole trip's page has the others on the cards of their parts. */
export function listed(data: ItineraryData): Question[] {
  const { only, part = null } = data;

  return questions(data).filter((one) => (only === null ? one.part?.id === part?.id : one.people.includes(only)));
}

/** Whether someone has a flight, train or drive on the trip. */
const travels = (items: Item[], id: string) => items.some(({ plan }: { plan: Pick<Plan, 'kind' | 'travelers'> }) => isJourney(plan.kind) && (plan.travelers.length === 0 || plan.travelers.includes(id)));

/** Who is coming to a part without anyone knowing how: they have no journey, and one there is open. */
export function unsureHow(data: ItineraryData): (part: TripPart, id: string) => boolean {
  const ways = questions(data).filter(({ item }) => item !== null && item.kind !== null && isJourney(item.kind));

  return (part, id) => ways.some((way) => way.part?.id === part.id && way.people.includes(id)) && !travels(data.items, id);
}
