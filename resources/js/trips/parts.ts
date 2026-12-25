import { joinNames, monthDay, weekday } from './days';
import { addDays, isJourney } from './legs';
import type { Item, Lane, Plan, TripPart } from './types';

/** The parts of a trip, such as a city or a drive. The rules are in docs/ITINERARY.md: change both together. */

const DAY = 86_400_000;

/** Days from the first date to the last, counting both. */
const days = (first: string, last: string) => Math.round((Date.parse(last) - Date.parse(first)) / DAY) + 1;

const later = (a: string, b: string) => (a > b ? a : b);
const earlier = (a: string, b: string) => (a < b ? a : b);

/** Whose a part is, by id. None named means everyone. */
export const peopleOf = (part: Pick<TripPart, 'travelers'>, everyone: string[]) => (part.travelers.length === 0 ? everyone : part.travelers);

/** What decides which part a plan is in. */
type Where = Pick<Plan, 'kind' | 'start_date' | 'end_date' | 'travelers'>;

/**
 * The part a plan is in by its days and people: one that its days touch and that someone on it is on. Of
 * several, the best one has the day it begins, or for a journey the day it arrives. Then it is the one that
 * shares the most days with it, has all of its people and few others, and is the later one: on the day
 * people move on, what is new is where they go.
 */
export function usualPart(plan: Where, parts: TripPart[], everyone: string[]): TripPart | null {
  const last = plan.end_date !== null && plan.end_date > plan.start_date ? plan.end_date : plan.start_date;
  const whose = plan.travelers.length === 0 ? everyone : plan.travelers;
  const day = isJourney(plan.kind) ? last : plan.start_date;
  let best: { part: TripPart; score: number[] } | null = null;
  for (const part of parts) {
    if (part.starts_on === null || part.ends_on === null) continue;
    const shared = days(later(plan.start_date, part.starts_on), earlier(last, part.ends_on));
    const on = peopleOf(part, everyone);
    const theirs = whose.filter((id) => on.includes(id)).length;
    // Before anyone is on the trip, everything is for everyone.
    if (shared < 1 || (theirs === 0 && whose.length > 0)) continue;
    const score = [part.starts_on <= day && day <= part.ends_on ? 1 : 0, shared, theirs, -on.length, Date.parse(part.starts_on)];
    const better = best === null ? 1 : score.map((value, i) => value - (best?.score[i] ?? 0)).find((by) => by !== 0) ?? 0;
    if (better > 0) best = { part, score };
  }

  return best?.part ?? null;
}

/** The part a plan is in: the one someone chose, or else the usual one. */
export function partOf(plan: Where & Pick<Plan, 'part_id'>, parts: TripPart[], everyone: string[]): TripPart | null {
  return parts.find(({ id }) => id === plan.part_id) ?? usualPart(plan, parts, everyone);
}

/** Its colour, which goes by its place among the parts. */
export const partTone = (part: TripPart, parts: TripPart[]) => parts.findIndex(({ id }) => id === part.id) % 4 + 1;

/** "Feb 13 to 18" */
export function datesOf({ starts_on: first, ends_on: last }: Pick<TripPart, 'starts_on' | 'ends_on'>): string {
  if (first === null || last === null) return 'No dates yet';
  if (first === last) return monthDay(first);

  return `${monthDay(first)} to ${first.slice(0, 7) === last.slice(0, 7) ? Number(last.slice(8)) : monthDay(last)}`;
}

export function whoOf(part: TripPart, lanes: Lane[]): string {
  const on = lanes.filter(({ id }) => peopleOf(part, lanes.map((lane) => lane.id)).includes(id));

  return on.length === lanes.length && lanes.length > 1 ? 'Everyone' : joinNames(on.map(({ name }) => name));
}

/** What says most about a part first: where people stay, what they do, then how they get there. */
const TELLING = ['lodging', 'event', 'drive', 'car', 'flight', 'train', 'ride'];

/** A part in one line: "Airbnb in Aspen, Skiing and 3 more". */
export function gist(items: Item[]): string {
  if (items.length === 0) return 'Nothing planned yet';
  const titles = [...new Set(items.toSorted((a, b) => TELLING.indexOf(a.plan.kind) - TELLING.indexOf(b.plan.kind)).map(({ plan }) => plan.title))];
  const shown = titles.slice(0, 2).join(', ');

  return titles.length > 2 ? `${shown} and ${titles.length - 2} more` : shown;
}

/** Several days in a row on one part. Days count from 0. `unsure` while it is not decided how they get there. */
export interface Stay { part: TripPart; from: number; days: number; unsure: boolean }

export interface Whereabouts {
  days: { date: string; weekday: string; day: string }[];
  people: { lane: Lane; stays: Stay[]; words: string }[];
}

/**
 * Who is on which part on which day. A day that belongs to two of someone's parts is the later one's.
 * Someone who lands after their part began, or leaves before it ends, is there from or until then.
 */
export function whereabouts(parts: TripPart[], lanes: Lane[], unsure: (part: TripPart, id: string) => boolean = () => false): Whereabouts | null {
  const dated = parts.flatMap((part) => (part.starts_on === null || part.ends_on === null ? [] : [{ part, from: part.starts_on, until: part.ends_on }]));
  if (dated.length === 0) return null;
  const first = dated.map(({ from }) => from).reduce(earlier);
  const count = days(first, dated.map(({ until }) => until).reduce(later));
  const dates = Array.from({ length: count }, (_, i) => addDays(first, i));
  const everyone = lanes.map(({ id }) => id);

  return {
    days: dates.map((date) => ({ date, weekday: weekday(date), day: monthDay(date) })),
    people: lanes.map((lane) => {
      const stays: Stay[] = [];
      for (const [at, date] of dates.entries()) {
        if ((lane.from.on !== null && date < lane.from.on) || (lane.until.on !== null && date > lane.until.on)) continue;
        const here = dated.filter(({ part, from, until }) => from <= date && date <= until && peopleOf(part, everyone).includes(lane.id)).toSorted((a, b) => (a.from < b.from ? -1 : 1)).at(-1);
        if (here === undefined) continue;
        const last = stays.at(-1);
        if (last !== undefined && last.part.id === here.part.id && last.from + last.days === at) last.days += 1;
        else stays.push({ part: here.part, from: at, days: 1, unsure: unsure(here.part, lane.id) });
      }
      const words = stays.map(({ part, from, days: length, unsure: how }) => `${part.name}, ${datesOf({ starts_on: dates[from] ?? first, ends_on: dates[from + length - 1] ?? first })}${how ? ', not decided how they get there' : ''}`).join('; ');

      return { lane, stays, words: words || 'On no part with dates' };
    }),
  };
}
