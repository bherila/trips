import { env as startEnv } from 'cloudflare:workers'
import { McpServer } from '@modelcontextprotocol/sdk/server/mcp.js'
import { WebStandardStreamableHTTPServerTransport } from '@modelcontextprotocol/sdk/server/webStandardStreamableHttp.js'
import { CfWorkerJsonSchemaValidator } from '@modelcontextprotocol/sdk/validation/cfworker'
import type { Transport } from '@modelcontextprotocol/sdk/shared/transport.js'
import { z } from 'zod'
import { loadMerged } from './data'
import { SDL, query, warm } from './graphql'

interface Env { DB: D1Database, SPIKE_SECRET?: string, INBOUND_TOKEN?: string, WARM: string, BUILD: string }


const encoder = new TextEncoder()
const text = (body: string, status = 200): Response => new Response(body, { status, headers: { 'Content-Type': 'text/plain', 'Cache-Control': 'no-store' } })
const json = (body: unknown, status = 200): Response => new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json', 'Cache-Control': 'no-store' } })

let key: Promise<CryptoKey> | undefined

/** `viewer.signature`: the same HMAC work a signed session cookie costs. */
async function viewerOf(request: Request, env: Env): Promise<string | null> {
  const secret = env.SPIKE_SECRET ?? ''
  const [viewer, signature] = (request.headers.get('Authorization') ?? '').replace(/^Bearer /, '').split('.')
  if (secret.length < 32 || !viewer || !signature || !/^[0-9a-f]{64}$/.test(signature)) return null
  key ??= crypto.subtle.importKey('raw', encoder.encode(secret), { name: 'HMAC', hash: 'SHA-256' }, false, ['verify'])
  const bytes = Uint8Array.from(signature.match(/../g)!, (pair) => Number.parseInt(pair, 16))
  return await crypto.subtle.verify('HMAC', await key, bytes, encoder.encode(viewer)) ? viewer : null
}

function mcp(env: Env, viewer: string): McpServer {
  const server = new McpServer({ name: 'itineraries-spike', version: '0.0.1' }, { jsonSchemaValidator: new CfWorkerJsonSchemaValidator() })
  server.registerTool('schema', { description: 'The GraphQL schema.', annotations: { readOnlyHint: true } }, () => ({ content: [{ type: 'text', text: SDL }] }))
  server.registerTool('query', { description: 'Run a read-only GraphQL query.', inputSchema: { query: z.string().max(4000), variables: z.record(z.string(), z.unknown()).optional() }, annotations: { readOnlyHint: true } },
    async (input) => ({ content: [{ type: 'text', text: JSON.stringify(await query(env.DB, viewer, input)) }] }))
  server.registerTool('merged_get', { description: 'One merged view.', inputSchema: { id: z.string().max(60) }, annotations: { readOnlyHint: true } },
    async ({ id }) => ({ content: [{ type: 'text', text: JSON.stringify(await loadMerged(env.DB, viewer, id)) }] }))
  return server
}

async function sameToken(given: string, expected: string): Promise<boolean> {
  const [a, b] = await Promise.all([given, expected].map((value) => crypto.subtle.digest('SHA-256', encoder.encode(value))))
  return crypto.subtle.timingSafeEqual(a!, b!)
}

/** Records only the shape of what the mail provider posts, never addresses, subjects or bodies. */
async function inbound(request: Request, env: Env): Promise<Response> {
  const given = (request.headers.get('Authorization') ?? '').replace(/^Bearer /, '')
  if (!env.INBOUND_TOKEN || !await sameToken(given, env.INBOUND_TOKEN)) return text('Unauthorized', 401)
  const body = await request.text()
  if (body.length > 2_000_000) return text('Too large', 413)
  let items: Record<string, unknown>[]
  try {
    items = (JSON.parse(body) as { items?: Record<string, unknown>[] }).items ?? []
  } catch {
    return text('Bad request', 400)
  }
  const size = (value: unknown): number => typeof value === 'string' ? value.length : 0
  const shape = items.slice(0, 10).map((item) => ({
    keys: Object.keys(item), text: size(item.RawTextBody), html: size(item.RawHtmlBody), markdown: size(item.ExtractedMarkdownMessage),
    authenticationResults: Object.keys((item.Headers ?? {}) as object).some((name) => name.toLowerCase() === 'authentication-results'),
    attachments: (Array.isArray(item.Attachments) ? item.Attachments : []).slice(0, 10).map((a: Record<string, unknown>) => ({ type: a.ContentType, bytes: a.ContentLength, token: typeof a.DownloadToken === 'string' })),
  }))
  await env.DB.prepare('INSERT INTO inbound (received_at, items, bytes, shape) VALUES (?, ?, ?, ?)').bind(new Date().toISOString(), items.length, body.length, JSON.stringify(shape)).run()
  return json({ ok: true })
}

async function serveMcp(request: Request, env: Env, viewer: string): Promise<Response> {
  const transport = new WebStandardStreamableHTTPServerTransport({ sessionIdGenerator: undefined, enableJsonResponse: true })
  await mcp(env, viewer).connect(transport)
  return transport.handleRequest(request)
}

/**
 * Two MCP calls while the Worker starts, over a stub transport because the real one makes random
 * ids, which Cloudflare refuses at startup. Neither call touches a binding.
 */
async function warmMcp(env: Env): Promise<void> {
  for (const params of [{ name: 'schema', arguments: {} }, { name: 'merged_get', arguments: { id: 1 } }]) {
    const server = mcp(env, 'warm')
    const answered = new Promise<void>((resolve) => {
      const transport: Transport = { start: async () => {}, close: async () => {}, send: async () => resolve() }
      void server.connect(transport).then(() => transport.onmessage?.({ jsonrpc: '2.0', id: 1, method: 'tools/call', params }))
    })
    await answered
  }
}

if ((startEnv as unknown as Env).WARM === '1') {
  warm()
  await warmMcp(startEnv as unknown as Env)
}

export default {
  async fetch(request, env): Promise<Response> {
    const path = new URL(request.url).pathname
    if (path === '/build') return text(env.BUILD)
    if (path === '/inbound' && request.method === 'POST') return inbound(request, env)
    const viewer = await viewerOf(request, env)
    if (viewer === null) return text('Unauthorized', 401)
    if (path === '/inbound') return json((await env.DB.prepare('SELECT * FROM inbound ORDER BY id DESC LIMIT 10').all()).results)
    if (path === '/rest/merged') return json(await loadMerged(env.DB, viewer, new URL(request.url).searchParams.get('id') ?? ''))
    if (path === '/graphql' && request.method === 'POST') return json(await query(env.DB, viewer, await request.json()))
    if (path === '/mcp' && request.method === 'POST') return serveMcp(request, env, viewer)
    return text('Not found', 404)
  },
} satisfies ExportedHandler<Env>
