export interface Person { id: string, name: string }
export interface Plan {
  id: string, kind: string, title: string, startsAt: string, endsAt: string | null, startZone: string | null, endZone: string | null
  place: string | null, confirmation: string | null, price: number | null, participants: Person[]
}
export interface Trip { id: string, title: string, owner: Person, plans: Plan[] }
export interface Comment { id: string, author: Person, text: string, at: string }
export interface Merged { id: string, title: string, startsOn: string, endsOn: string, trips: Trip[], shared: Plan[], gaps: { person: Person, plan: Plan, message: string }[], comments: Comment[] }

interface PlanRow {
  id: string, trip_id: string | null, kind: string, title: string, starts_at: string, ends_at: string | null, start_zone: string | null
  end_zone: string | null, place: string | null, confirmation: string | null, price: number | null
}

/**
 * Loads one merged view in a single D1 batch and applies the privacy rule here, so nothing above
 * this function can reach a confirmation number or price the viewer may not see.
 */
export async function loadMerged(db: D1Database, viewer: string, id: string): Promise<Merged | null> {
  const [head, trips, plans, links, people, comments] = await db.batch([
    db.prepare('SELECT * FROM merged WHERE id = ?1 AND EXISTS (SELECT 1 FROM trips WHERE merged_id = ?1 AND owner_id = ?2)').bind(id, viewer),
    db.prepare('SELECT id, title, owner_id FROM trips WHERE merged_id = ?').bind(id),
    db.prepare('SELECT * FROM plans WHERE merged_id = ? ORDER BY starts_at').bind(id),
    db.prepare('SELECT pp.plan_id, pp.person_id FROM plan_people pp JOIN plans p ON p.id = pp.plan_id WHERE p.merged_id = ?').bind(id),
    db.prepare('SELECT id, name FROM people WHERE id IN (SELECT owner_id FROM trips WHERE merged_id = ?1 UNION SELECT author_id FROM comments WHERE merged_id = ?1 UNION SELECT pp.person_id FROM plan_people pp JOIN plans p ON p.id = pp.plan_id WHERE p.merged_id = ?1)').bind(id),
    db.prepare('SELECT id, author_id, body, at FROM comments WHERE merged_id = ? ORDER BY at DESC LIMIT 50').bind(id),
  ])
  const row = head!.results[0] as { id: string, title: string, starts_on: string, ends_on: string } | undefined
  if (!row) return null

  const byId = new Map((people!.results as unknown as Person[]).map((p) => [p.id, p]))
  const who = (key: string): Person => byId.get(key) ?? { id: key, name: 'Someone' }
  const on = new Map<string, Person[]>()
  for (const link of links!.results as { plan_id: string, person_id: string }[]) {
    const list = on.get(link.plan_id)
    if (list) list.push(who(link.person_id))
    else on.set(link.plan_id, [who(link.person_id)])
  }
  const result: Merged = { id: row.id, title: row.title, startsOn: row.starts_on, endsOn: row.ends_on, trips: [], shared: [], gaps: [], comments: [] }
  const tripById = new Map<string, Trip>()
  for (const trip of trips!.results as { id: string, title: string, owner_id: string }[]) {
    const entry: Trip = { id: trip.id, title: trip.title, owner: who(trip.owner_id), plans: [] }
    tripById.set(trip.id, entry)
    result.trips.push(entry)
  }
  const rides = new Set<string>()
  const flights: [Person, Plan][] = []
  for (const p of plans!.results as unknown as PlanRow[]) {
    const trip = p.trip_id === null ? undefined : tripById.get(p.trip_id)
    const own = trip?.owner.id === viewer
    const plan: Plan = {
      id: p.id, kind: p.kind, title: p.title, startsAt: p.starts_at, endsAt: p.ends_at, startZone: p.start_zone, endZone: p.end_zone, place: p.place,
      confirmation: own ? p.confirmation : null, price: own ? p.price : null, participants: on.get(p.id) ?? [],
    }
    if (trip) trip.plans.push(plan)
    else result.shared.push(plan)
    if (p.kind === 'RIDE') for (const person of plan.participants) rides.add(person.id + p.starts_at.slice(0, 10))
    if (p.kind === 'FLIGHT' && trip) flights.push([trip.owner, plan])
  }
  for (const [person, plan] of flights) {
    if (!rides.has(person.id + plan.startsAt.slice(0, 10))) result.gaps.push({ person, plan, message: 'No ride yet' })
  }
  result.comments = (comments!.results as { id: string, author_id: string, body: string, at: string }[]).map((c) => ({ id: c.id, author: who(c.author_id), text: c.body, at: c.at }))

  return result
}
