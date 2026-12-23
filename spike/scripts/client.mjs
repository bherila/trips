import { createHmac } from 'node:crypto'

export const AD_HOC = 'query($id: ID!) { merged(id: $id) { id title trips { title owner { name } plans { ...L } } shared { ...L } gaps { message person { name } plan { title } } comments { text author { name } } } } fragment L on Plan { id kind title startsAt endsAt startZone endZone place confirmation price participants { id name } }'
export function client(base, secret, viewer = 'p0', tag = '') {
  const auth = `Bearer ${viewer}.${createHmac('sha256', secret).update(viewer).digest('hex')}`
  const post = (path, body) => fetch(`${base}${path}?tag=${tag}`, { method: 'POST', headers: { Authorization: auth, 'Content-Type': 'application/json', Accept: 'application/json, text/event-stream' }, body: JSON.stringify(body) })
  return {
    rest: (id) => fetch(`${base}/rest/merged?id=${id}&tag=${tag}`, { headers: { Authorization: auth } }),
    stored: (id) => post('/graphql', { stored: 'merged', variables: { id } }),
    adhoc: (id) => post('/graphql', { query: AD_HOC, variables: { id } }),
    mcp: (id) => post('/mcp', { jsonrpc: '2.0', id: 1, method: 'tools/call', params: { name: 'query', arguments: { query: AD_HOC, variables: { id } } } }),
    tool: (id) => post('/mcp', { jsonrpc: '2.0', id: 1, method: 'tools/call', params: { name: 'merged_get', arguments: { id } } }),
    raw: post,
    inbound: () => fetch(`${base}/inbound`, { headers: { Authorization: auth } }),
  }
}
