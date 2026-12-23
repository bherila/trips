import { type DocumentNode, type ExecutionResult, GraphQLError, buildSchema, execute, parse, specifiedRules, validate } from 'graphql'
import { type Merged, loadMerged } from './data'

export const SDL = `
type Query { merged(id: ID!): Merged }
type Person { id: ID! name: String! }
type Merged { id: ID! title: String! startsOn: String! endsOn: String! trips: [Trip!]! shared: [Plan!]! gaps: [Gap!]! comments: [Comment!]! }
type Gap { person: Person! plan: Plan! message: String! }
type Trip { id: ID! title: String! owner: Person! plans: [Plan!]! }
type Plan { id: ID! kind: String! title: String! startsAt: String! endsAt: String startZone: String endZone: String place: String confirmation: String price: Float participants: [Person!]! }
type Comment { id: ID! author: Person! text: String! at: String! }`

const schema = buildSchema(SDL)
const PLAN = 'fragment L on Plan { id kind title startsAt endsAt startZone endZone place confirmation price participants { id name } }'

/** Our own pages name a query; it was checked when the app was built, so it skips validation. */
const STORED: Record<string, DocumentNode> = {
  merged: parse(`query($id: ID!) { merged(id: $id) { id title startsOn endsOn trips { id title owner { id name } plans { ...L } } shared { ...L } gaps { message person { id name } plan { id title } } } } ${PLAN}`),
  comments: parse('query($id: ID!) { merged(id: $id) { comments { id text at author { id name } } } }'),
}
export const AD_HOC = `query($id: ID!) { merged(id: $id) { id title trips { title owner { name } plans { ...L } } shared { ...L } gaps { message person { name } plan { title } } comments { text author { name } } } } ${PLAN}`
const MAX_QUERY = 4000
const MAX_TOKENS = 500
const MAX_DEPTH = 8

type Load = (id: string) => Promise<Merged | null> | Merged | null

function depth(source: string): number {
  let now = 0
  let most = 0
  for (const c of source) {
    if (c === '{') most = Math.max(most, ++now)
    else if (c === '}') now -= 1
  }
  return most
}

function run(document: DocumentNode, load: Load, variables: Record<string, unknown>): Promise<ExecutionResult> | ExecutionResult {
  return execute({ schema, document, rootValue: { merged: ({ id }: { id: string }) => load(id) }, variableValues: variables })
}

export async function query(db: D1Database, viewer: string, input: { stored?: string, query?: string, variables?: Record<string, unknown> }): Promise<ExecutionResult> {
  let document = input.stored === undefined ? undefined : STORED[input.stored]
  if (!document) {
    const source = input.query ?? ''
    if (source === '' || source.length > MAX_QUERY || depth(source) > MAX_DEPTH) return { errors: [new GraphQLError('The query is missing, too long or too deep.')] }
    try {
      document = parse(source, { maxTokens: MAX_TOKENS })
    } catch (cause) {
      return { errors: [cause as GraphQLError] }
    }
    const errors = validate(schema, document, specifiedRules, { maxErrors: 5 })
    if (errors.length > 0) return { errors }
  }

  // One load per request, however many times or aliases the query asks for the same view.
  const seen = new Map<string, Promise<Merged | null>>()
  return run(document, (id) => {
    let found = seen.get(id)
    if (!found) seen.set(id, found = seen.size < 3 ? loadMerged(db, viewer, id) : Promise.reject(new Error('Too many merged views in one query.')))
    return found
  }, input.variables ?? {})
}

/** Runs the parser, validator and executor once while the Worker starts, outside the request's CPU limit. */
export function warm(): void {
  const person = { id: 'p', name: 'P' }
  const plan = { id: 'l', kind: 'FLIGHT', title: 'T', startsAt: 'a', endsAt: null, startZone: null, endZone: null, place: null, confirmation: null, price: null, participants: [person] }
  const sample: Merged = { id: 'm', title: 'M', startsOn: 'a', endsOn: 'b', trips: [{ id: 't', title: 'T', owner: person, plans: Array.from({ length: 20 }, () => plan) }], shared: [plan], gaps: [{ person, plan, message: 'm' }], comments: [{ id: 'c', author: person, text: 't', at: 'a' }] }
  for (let i = 0; i < 5; i += 1) {
    const document = parse(AD_HOC)
    validate(schema, document, specifiedRules)
    JSON.stringify(run(document, () => sample, { id: 'm' }))
  }
}
