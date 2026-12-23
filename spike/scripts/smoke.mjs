// Checks every route against a running Worker: BASE and SPIKE_SECRET, optionally INBOUND_TOKEN.
import assert from 'node:assert/strict'
import { client } from './client.mjs'

const { BASE: base = 'http://localhost:8787', SPIKE_SECRET: secret, INBOUND_TOKEN: token } = process.env
const api = client(base, secret)
assert.equal((await fetch(`${base}/rest/merged?id=m-small`)).status, 401)
const rest = await (await api.rest('m-small')).json()
assert.equal(rest.trips.length, 5)
const stored = await (await api.stored('m-small')).json()
assert.equal(stored.errors, undefined, JSON.stringify(stored.errors))
const adhoc = await (await api.adhoc('m-small')).json()
assert.equal(adhoc.data.merged.comments.length, 30)
const viaMcp = await (await api.mcp('m-small')).json()
assert.deepEqual(JSON.parse(viaMcp.result.content[0].text), adhoc)
// The privacy rule: the viewer's own confirmation numbers only, by every route.
for (const view of [rest, stored.data.merged, adhoc.data.merged]) {
  assert.ok(view.trips[0].plans.every((plan) => plan.confirmation !== null))
  assert.ok(view.trips.slice(1).flatMap((trip) => trip.plans).concat(view.shared).every((plan) => plan.confirmation === null && plan.price === null))
}
assert.deepEqual(JSON.parse((await (await api.tool('m-small')).json()).result.content[0].text), rest)
// Someone with no trip in the view sees nothing.
assert.equal(await (await client(base, secret, 'p11').rest('m-small')).json(), null)
assert.ok((await (await api.raw('/graphql', { query: '{' + 'a{'.repeat(20) + 'b' + '}'.repeat(21) })).json()).errors)
if (token) {
  const send = (bearer) => fetch(`${base}/inbound`, { method: 'POST', headers: { Authorization: `Bearer ${bearer}` }, body: JSON.stringify({ items: [{ Subject: 'private', RawTextBody: 'hello', Headers: {}, Attachments: [] }] }) })
  assert.equal((await send('wrong')).status, 401)
  assert.equal((await send(token)).status, 200)
  assert.ok(!JSON.stringify(await (await api.inbound()).json()).includes('private'))
}
console.log('smoke passed')
