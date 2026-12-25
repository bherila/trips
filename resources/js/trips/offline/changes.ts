import type { Plan, PlanKind } from '../types';

/**
 * What someone changed about a plan, and how that goes together with what someone else changed
 * meanwhile. Plain functions; the rules are in docs/OFFLINE.md.
 */

/** A plan as the form sends it. `travelers` is left out when the server knows who it is for, and `renters` unless it is a rental car. */
export interface PlanBody {
  kind: PlanKind;
  title: string;
  start_date: string;
  start_time: string | null;
  start_zone: string;
  end_date: string | null;
  end_time: string | null;
  end_zone: string | null;
  start_place: string | null;
  end_place: string | null;
  provider: string | null;
  confirmation: string | null;
  price_cents: number | null;
  currency: string | null;
  notes: string | null;
  travelers?: string[];
  renters?: string[];
  /** Left out when the trip has no parts. */
  part_id?: string | null;
  /** The open item a new plan settles. The server does not keep it with the plan. */
  decides?: string;
}

/** Fields that only make sense together count as one. */
const PARTS = {
  Kind: ['kind'],
  Name: ['title'],
  'Dates and times': ['start_date', 'start_time', 'start_zone', 'end_date', 'end_time', 'end_zone'],
  From: ['start_place'],
  To: ['end_place'],
  Company: ['provider'],
  'Confirmation number': ['confirmation'],
  Price: ['price_cents', 'currency'],
  Notes: ['notes'],
  'Who it is for': ['travelers'],
  'Who rents it': ['renters'],
  'Part of the trip': ['part_id'],
} as const satisfies Record<string, readonly (keyof PlanBody)[]>;

export type Part = keyof typeof PARTS;

const text = (value: string | null | undefined) => value?.trim() || null;

/** As the server keeps it, so that two ways of saying the same are not a change. */
export function tidy(body: PlanBody | Plan): PlanBody {
  const ends = text(body.end_date);

  return {
    kind: body.kind,
    title: body.title.trim(),
    start_date: body.start_date,
    start_time: text(body.start_time),
    start_zone: body.start_zone,
    end_date: ends,
    end_time: ends === null ? null : text(body.end_time),
    end_zone: ends === null ? null : text(body.end_zone) ?? body.start_zone,
    start_place: text(body.start_place),
    end_place: text(body.end_place),
    provider: text(body.provider),
    confirmation: text(body.confirmation),
    price_cents: body.price_cents,
    currency: body.price_cents === null ? null : body.currency ?? 'USD',
    notes: text(body.notes),
    ...(body.travelers === undefined ? {} : { travelers: body.travelers.toSorted() }),
    ...(body.kind !== 'car' || body.renters === undefined ? {} : { renters: body.renters.toSorted() }),
    ...(body.part_id === undefined ? {} : { part_id: body.part_id }),
    ...('decides' in body && body.decides !== undefined ? { decides: body.decides } : {}),
  };
}

const pick = (body: PlanBody, part: Part) => JSON.stringify(PARTS[part].map((field) => body[field as keyof PlanBody] ?? null));

/**
 * What differs. A body that does not say who a plan is for, who rents it or which part it is in changes nothing about
 * that. Before a car says who rents it, nobody does.
 */
export function changedParts(before: PlanBody, after: PlanBody): Part[] {
  const from = { ...before, renters: before.renters ?? [] };

  return (Object.keys(PARTS) as Part[]).filter((part) => {
    if (part === 'Who it is for' && (before.travelers === undefined || after.travelers === undefined)) return false;
    if (part === 'Who rents it' && after.renters === undefined) return false;
    if (part === 'Part of the trip' && after.part_id === undefined) return false;

    return pick(from, part) !== pick(after, part);
  });
}

export function sameBody(a: PlanBody, b: PlanBody): boolean {
  return changedParts(a, b).length === 0;
}

/** `theirs` with the given parts of `mine`. */
export function take(theirs: PlanBody, mine: PlanBody, parts: Part[]): PlanBody {
  return { ...theirs, ...Object.fromEntries(parts.flatMap((part) => PARTS[part].map((field) => [field, mine[field as keyof PlanBody]]))) };
}

/**
 * Both started from `before`. What only one of them changed is kept from that one; `clashes` are the
 * parts that both changed, to something else each.
 */
export function combine(before: PlanBody, mine: PlanBody, theirs: PlanBody): { body: PlanBody; clashes: Part[] } {
  const changed = changedParts(before, mine);
  const differs = new Set(changedParts(theirs, mine));
  const theyChanged = new Set(changedParts(before, theirs));

  return { body: take(theirs, mine, changed), clashes: changed.filter((part) => theyChanged.has(part) && differs.has(part)) };
}

/** What one part says, for someone who has to choose. `names` are the trip's travelers and parts by id. */
export function describe(body: PlanBody, part: Part, names: Record<string, string>): string {
  if (part === 'Dates and times') {
    const end = body.end_date === null ? '' : ` to ${body.end_date === body.start_date ? '' : `${body.end_date} `}${body.end_time ?? ''}`.trimEnd();

    return `${body.start_date} ${body.start_time ?? ''}`.trimEnd() + (end === ' to' ? '' : end);
  }
  if (part === 'Price') return body.price_cents === null ? 'none' : `${(body.price_cents / 100).toFixed(2)} ${body.currency}`;
  if (part === 'Who rents it') return (body.renters ?? []).map((id) => names[id] ?? 'someone').join(' or ') || 'nobody yet';
  if (part === 'Who it is for') return (body.travelers ?? []).map((id) => names[id] ?? 'someone').join(', ') || 'everyone';
  if (part === 'Part of the trip') return body.part_id ? names[body.part_id] ?? 'another part' : 'by its dates and people';

  return String(body[PARTS[part][0]] ?? '') || 'none';
}
