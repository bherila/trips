// Measures the CPU time Cloudflare bills, from `wrangler tail` (a Worker cannot time its own CPU).
// Each "first" sample follows a new deployment, so it runs in a fresh isolate.
// Usage: BASE=https://… SPIKE_SECRET=… node scripts/bench.mjs [rounds]
import { spawn, spawnSync } from 'node:child_process'
import { setTimeout as sleep } from 'node:timers/promises'
import { client } from './client.mjs'

const { BASE: base, SPIKE_SECRET: secret, CONFIG: config = 'wrangler.jsonc' } = process.env
if (!base || !secret) throw new Error('Set BASE and SPIKE_SECRET')
const rounds = Number(process.argv[2] ?? 4)
const cpu = new Map()
let open = null

async function tail() {
  open?.kill()
  const child = spawn('pnpm', ['exec', 'wrangler', 'tail', '--config', config, '--format', 'json'], { stdio: ['ignore', 'pipe', 'inherit'] })
  open = child
  let buffer = ''
  child.stdout.on('data', (chunk) => {
    buffer += chunk
    for (let end; (end = buffer.indexOf('\n}\n')) >= 0; buffer = buffer.slice(end + 3)) {
      const event = JSON.parse(buffer.slice(buffer.indexOf('{'), end + 2))
      const tag = event.event?.request?.url && new URL(event.event.request.url).searchParams.get('tag')
      if (tag) cpu.set(tag, { ms: event.cpuTime, outcome: event.outcome })
    }
  })
  await sleep(6000)
}

async function deploy(warm, build) {
  const done = spawnSync('pnpm', ['exec', 'wrangler', 'deploy', '--config', config, '--var', `WARM:${warm}`, '--var', `BUILD:${build}`], { encoding: 'utf8' })
  if (done.status !== 0) throw new Error(done.stderr || done.stdout)
  for (let hits = 0, i = 0; hits < 3; i += 1) {
    if (i > 60) throw new Error('The new version never answered')
    hits = await (await fetch(`${base}/build`)).text() === build ? hits + 1 : 0
    await sleep(500)
  }
  await tail()
}

const plan = []
for (const warm of ['0', '1']) for (const kind of ['rest', 'stored', 'adhoc', 'mcp']) for (const size of ['m-small', 'm-large']) plan.push({ warm, kind, size })
const rows = plan.map((entry) => ({ ...entry, first: [], later: [] }))
try {
  for (let round = 0; round < rounds; round += 1) {
    for (const [index, row] of rows.entries()) {
      const build = `r${round}i${index}t${Date.now()}`
      await deploy(row.warm, build)
      for (let n = 0; n < 12; n += 1) {
        const tag = `${build}n${n}`
        const response = await client(base, secret, 'p0', tag)[row.kind](row.size)
        await response.arrayBuffer()
        ;(n === 0 ? row.first : row.later).push({ tag, status: response.status })
      }
      await sleep(3000)
      console.error(build, row.kind, row.size, 'warm', row.warm, 'first', cpu.get(row.first.at(-1).tag))
    }
  }
} finally {
  open?.kill()
}
const stats = (samples) => {
  const seen = samples.map((s) => cpu.get(s.tag)).filter(Boolean)
  const ms = seen.map((s) => s.ms).sort((a, b) => a - b)
  return { n: ms.length, median: ms[Math.floor(ms.length / 2)], max: ms.at(-1), failed: samples.filter((s) => s.status !== 200).length, over: seen.filter((s) => s.outcome === 'exceededCpu').length }
}
console.table(rows.map((r) => {
  const first = stats(r.first)
  const later = stats(r.later)
  return { kind: r.kind, size: r.size, warmedAtStart: r.warm === '1', firstMedian: first.median, firstMax: first.max, firstFailed: first.failed, laterMedian: later.median, laterMax: later.max, laterFailed: later.failed, samples: `${first.n}/${later.n}`, exceededCpu: first.over + later.over }
}))
