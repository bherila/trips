import { flightNumber } from './flights';
import { addDays, airportCode, isJourney, moment } from './legs';
import { partOf, peopleOf } from './parts';
import type { Item, ItineraryData, Lane, RideSlot } from './types';

/**
 * Lays a trip out by day and column. The rules are in docs/ITINERARY.md: change both together.
 *
 * Days are the local dates of each place. Someone's flights, trains and drives say who they travel with.
 */

const HALF_DAY = 12 * 3_600_000;

/** People who travel together, in one column. */
export interface Column { lanes: Lane[]; tone: number }

/** Where a card goes. Columns count from 1. */
interface Place {
  column: number;
  span: number;
  everyone: boolean;
  /** Whether the card has to say who it is for, because the columns it is in do not. */
  named: boolean;
  who: string;
  tone: number;
  /** For each column, whether someone in it is there at that moment. */
  here: boolean[];
}

export type Entry = Place & { key: string } & ({ is: 'plan' | 'landing'; item: Item } | { is: 'slot'; slot: RideSlot });

export interface Day {
  key: string;
  label: string;
  /** The dates of several days with nothing planned. */
  detail: string | null;
  columns: Column[];
  /** Whether the columns are not those of the day before, so their names have to be said again. */
  regrouped: boolean;
  /** None when nothing is planned. */
  entries: Entry[];
  here: boolean[];
}

const format = (date: string, options: Intl.DateTimeFormatOptions) => new Date(`${date}T00:00Z`).toLocaleDateString('en-US', { timeZone: 'UTC', ...options });
export const monthDay = (date: string) => format(date, { month: 'short', day: 'numeric' });
export const weekday = (date: string) => format(date, { weekday: 'short' });

export function joinNames(names: string[]): string {
  return names.length < 2 ? names.join('') : `${names.slice(0, -1).join(', ')} and ${names.at(-1)}`;
}

const place = (name: string) => airportCode(name) ?? name.trim().toLowerCase();

/**
 * The flight or train itself, which is the same for people who booked it separately: its number, its
 * day and both places. A plan that does not say all of that is only the same as itself, and so is a
 * drive: two cars may set out together.
 */
export function journey({ plan }: Item): string {
  // An airline that is not in flights.ts, or a train: "Amtrak 171", or "Train 171" with the company in its own field.
  const [, name = '', number = null] = /^(.*?)\s*#?(\d+)$/.exec(plan.title.trim()) ?? [];
  if (plan.kind === 'drive' || number === null || !plan.start_place || !plan.end_place) return plan.id;
  const company = /^(flight|train)?$/i.test(name) ? plan.provider ?? '' : name;

  return [plan.kind, flightNumber(plan) ?? `${company.trim().toLowerCase()} ${Number(number)}`, plan.start_date, place(plan.start_place), place(plan.end_place)].join('|');
}

/** The day a flight, train or drive arrives when that is after the day it leaves, as a red-eye does. */
export function landsLater(item: Item): string | null {
  const { start_date: leaves, end_date: lands } = item.plan;

  return isJourney(item.plan.kind) && lands !== null && lands > leaves ? lands : null;
}

/** Without a moment, or when only the day is known, the day decides. */
function isHere({ from, until }: Lane, date: string, at: number | null): boolean {
  return (from.on === null || date >= from.on)
    && (until.on === null || date <= until.on)
    && (from.at === null || at === null || at >= Date.parse(from.at))
    && (until.at === null || at === null || at < Date.parse(until.at));
}

/**
 * Which flight, train or drive someone's day belongs to: people with the same answer travel together. It is
 * the last one they took, or before that their first one. A side trip that ends where it began is
 * forgotten, so they are back with whoever stayed. A day on which they travel also counts everything
 * they take that day, so people who meet at a connection are together from the next day.
 */
function party(legs: Item[], day: string): string | null {
  const taken: Item[] = [];
  for (const leg of legs.filter(({ plan }) => plan.start_date <= day)) {
    const back = leg.plan.end_place ? taken.findIndex(({ plan }) => plan.start_place === leg.plan.end_place) : -1;
    if (back > 0) taken.splice(back);
    else taken.push(leg);
  }
  const latest = taken.at(-1) ?? legs[0];
  const today = legs.filter((leg) => leg.plan.start_date <= day && day <= (landsLater(leg) ?? leg.plan.start_date));

  return latest === undefined ? null : [latest, ...today].map(journey).join(' ');
}

/** Above this many people, trying every order costs too much. */
const MOST = 6;

function* orders<T>(items: T[]): Generator<T[]> {
  if (items.length < 2) yield items;
  else for (const [i, first] of items.entries()) for (const rest of orders(items.toSpliced(i, 1))) yield [first, ...rest];
}

/**
 * Orders people so that a plan for several can be one card across neighbours: a driver ends up
 * between the people they pick up. Keeps the given order when nothing is gained.
 */
export function bestOrder(people: string[], plans: string[][]): string[] {
  const shared = [...new Map(plans.map((ids) => [ids.join(' '), ids])).values()].filter((ids) => ids.length > 1 && ids.length < people.length);
  if (shared.length === 0 || people.length > MOST) return people;
  const broken = (order: string[]) => shared.filter((ids) => {
    const at = ids.map((id) => order.indexOf(id));

    return Math.max(...at) - Math.min(...at) + 1 !== ids.length;
  }).length;
  let best = people;
  let fewest = broken(people);
  for (const order of orders(people)) {
    if (fewest === 0) break;
    const count = broken(order);
    if (count < fewest) [best, fewest] = [order, count];
  }

  return best;
}

/** Select the part before filtering. Hiding a traveler must never move a plan to another part. */
export function schedule({ lanes, items, slots, parts = [], part = null, only }: ItineraryData) {
  if (only !== null) {
    const includes = (ids: string[]) => ids.length === 0 || ids.includes(only);
    const rides = new Set(slots.filter(({ travelers }) => includes(travelers)).map(({ plan_id }) => plan_id));

    return { lanes: lanes.filter(({ id }) => id === only), items: items.filter(({ plan }) => includes(plan.travelers) || rides.has(plan.id)) };
  }
  if (part === null) return { lanes, items };
  const everyone = lanes.map(({ id }) => id);
  const plans = items.filter(({ plan }) => partOf(plan, parts, everyone)?.id === part.id);
  const on = new Set([...peopleOf(part, everyone), ...plans.flatMap(({ plan }) => plan.travelers)]);

  return { lanes: lanes.filter(({ id }) => on.has(id)), items: plans };
}

/** A date without a clock time lasts through that local day, including clock changes. */
export function isPast({ plan, starts_at, ends_at }: Item, now: number): boolean {
  if (ends_at !== null && plan.end_time !== null) return Date.parse(ends_at) <= now;
  if (plan.end_date === null && plan.start_time !== null) return Date.parse(starts_at) <= now;
  const zone = plan.end_date === null ? plan.start_zone : plan.end_zone ?? plan.start_zone;

  return moment(addDays(plan.end_date ?? plan.start_date, 1), '00:00', zone) <= now;
}

/** Include overlapping stays and the journeys that arrive or leave exactly at the boundary. */
export function overlaps({ plan, starts_at, ends_at }: Item, { from, until }: Lane): boolean {
  const end = plan.end_date === null ? plan.start_time : plan.end_time;
  // Across the date line the arrival day can be earlier than the departure day.
  const last = plan.end_date ?? plan.start_date;
  if (from.on !== null && last < from.on && plan.start_date < from.on) return false;
  if (until.on !== null && plan.start_date > until.on && last > until.on) return false;
  if (from.at !== null && end !== null && Date.parse(ends_at ?? starts_at) < Date.parse(from.at)) return false;
  if (until.at !== null && plan.start_time !== null && Date.parse(starts_at) > Date.parse(until.at)) return false;

  return true;
}

/**
 * Show the chosen plans and travelers. All their journeys, even before the first visible day,
 * still say who shares a column.
 */
export function layOut(data: ItineraryData, { lanes, items } = schedule(data)): Day[] {
  const { lanes: all, items: every, slots } = data;
  const ids = lanes.map(({ id }) => id);
  /** In the order people were added. A plan for nobody in particular is for everyone. */
  const covers = (travelers: string[]) => (travelers.length === 0 ? lanes : lanes.filter(({ id }) => travelers.includes(id)));
  const order = bestOrder(ids, items.map(({ plan }) => covers(plan.travelers).map(({ id }) => id)));
  const travels = every.filter(({ plan }) => isJourney(plan.kind));
  // One flight that someone has two plans for, such as their own booking and the family's, counts once.
  const legs = new Map(ids.map((id) => [id, [...new Map(travels.filter(({ plan }) => covers(plan.travelers).some((lane) => lane.id === id)).map((leg) => [journey(leg), leg])).values()]]));
  // The colour follows the order people were added, so it stays put when columns move.
  const tone = (people: Lane[]) => Math.max(0, all.findIndex((lane) => people.includes(lane))) % 4 + 1;

  const columnsOn = (day: string): Column[] => {
    const groups = new Map<string, string[]>();
    for (const id of order) {
      const key = party(legs.get(id) ?? [], day) ?? `alone ${id}`;
      groups.set(key, [...groups.get(key) ?? [], id]);
    }

    return [...groups.values()].map((group) => {
      const people = covers(group);

      return { lanes: people, tone: tone(people) };
    });
  };

  const put = (travelers: string[], columns: Column[], date: string, at: number): Place => {
    const people = covers(travelers);
    const inColumns = columns.flatMap((column, i) => (column.lanes.some((lane) => people.includes(lane)) ? [i] : []));
    const first = inColumns[0] ?? 0;
    // Across the columns when they are neighbours, else on the first.
    const span = inColumns.length > 0 && (inColumns.at(-1) ?? 0) - first + 1 === inColumns.length ? inColumns.length : 1;

    return {
      column: first + 1,
      span,
      everyone: lanes.length > 1 && (travelers.length === 0 || all.every(({ id }) => travelers.includes(id))),
      named: columns.slice(first, first + span).flatMap((column) => column.lanes).length !== people.length || span !== Math.max(1, inColumns.length),
      who: joinNames(people.map(({ name }) => name)),
      tone: tone(people),
      here: columns.map((column) => column.lanes.some((lane) => isHere(lane, date, at))),
    };
  };

  type Card = { travelers: string[]; at: number; make: (where: Place) => Entry };
  const days = new Map<string, { sort: number; cards: Card[] }[]>();
  const add = (day: string, sort: number, cards: Card[]) => {
    // A shared ride prompt can be attached to a different person's booking of the same flight.
    const wanted = cards.filter(({ travelers }) => travelers.length === 0 || covers(travelers).length > 0);
    if (wanted.length > 0) days.set(day, [...days.get(day) ?? [], { sort, cards: wanted }]);
  };
  for (const item of items) {
    const { plan } = item;
    const starts = Date.parse(item.starts_at);
    const ends = item.ends_at === null ? starts : Date.parse(item.ends_at);
    // Only the day is known: count it as the middle of the day, so arrival morning is not "there".
    const at = plan.start_time === null ? starts + HALF_DAY : starts;
    const until = item.ends_at === null ? at : plan.end_time === null ? ends + HALF_DAY : ends;
    const rides = (edge: 'start' | 'end', when: number): Card[] => slots.filter((slot) => slot.plan_id === plan.id && slot.edge === edge)
      .map((slot) => ({ travelers: slot.travelers, at: when, make: (where) => ({ ...where, is: 'slot', key: `${plan.id} ${edge} ${slot.who}`, slot }) }));
    const card = (is: 'plan' | 'landing', when: number): Card => ({ travelers: plan.travelers, at: when, make: (where) => ({ ...where, is, key: `${plan.id} ${is}`, item }) });
    const lands = landsLater(item);
    if (lands === null) add(plan.start_date, starts, [...rides('start', at - 60_000), card('plan', at), ...rides('end', until + 60_000)]);
    else {
      add(plan.start_date, starts, [...rides('start', at - 60_000), card('plan', at)]);
      add(lands, ends, [card('landing', until), ...rides('end', until + 60_000)]);
    }
  }

  const result: Day[] = [];
  let columns: Column[] = [];
  const same = (next: Column[]) => JSON.stringify(next) === JSON.stringify(columns);
  let previous: string | null = null;
  for (const [date, rows] of [...days].toSorted(([a], [b]) => (a < b ? -1 : 1))) {
    const first = previous === null ? date : addDays(previous, 1);
    if (first < date) {
      const last = addDays(date, -1);
      // People keep their columns until the next day with something on it.
      const here = columns.map((column) => column.lanes.some((lane) => isHere(lane, first, null)));
      const label = first === last ? `${weekday(first)}, ${monthDay(first)}` : `${weekday(first)} to ${weekday(last)}`;
      const sameMonth = first.slice(0, 7) === last.slice(0, 7);
      const detail = first === last ? null : `${monthDay(first)} to ${sameMonth ? Number(last.slice(8)) : monthDay(last)}`;
      result.push({ key: first, label, detail, columns, regrouped: false, entries: [], here });
    }
    const next = columnsOn(date);
    const regrouped = previous !== null && !same(next);
    columns = next;
    const entries = rows.toSorted((a, b) => a.sort - b.sort).flatMap(({ cards }) => cards).map(({ travelers, at, make }) => make(put(travelers, next, date, at)));
    result.push({ key: date, label: `${weekday(date)}, ${monthDay(date)}`, detail: null, columns, regrouped, entries, here: [] });
    previous = date;
  }

  return result;
}
