// Measures the CPU time Cloudflare bills, from `wrangler tail` (a Worker cannot time its own CPU).
// Every variant gets its own temporary Worker, so they run side by side. Each "first" sample
// follows a new deployment, so it runs in a fresh isolate. Removes its Workers at the end.
// Usage: BASE=https://<worker>.<account>.workers.dev SPIKE_SECRET=… SECRETS_FILE=… node scripts/bench.mjs [rounds]
// A family-sized view gets every round; the large one gets two.
import { execFile, spawn } from 'node:child_process'
import { setTimeout as sleep } from 'node:timers/promises'
import { promisify } from 'node:util'
import { client } from './client.mjs'

const run = promisify(execFile)
const { BASE: base, SPIKE_SECRET: secret, SECRETS_FILE: secretsFile, CONFIG: config = 'wrangler.jsonc' } = process.env
if (!base || !secret || !secretsFile) throw new Error('Set BASE, SPIKE_SECRET and SECRETS_FILE')
const rounds = Number(process.argv[2] ?? 5)
const LATER = 6
// The log stream drops events when requests come quickly, so they are spaced out.
const GAP = 500
const wrangler = (...args) => run('pnpm', ['exec', 'wrangler', ...args, '--config', config], { maxBuffer: 1e8 })
const cpu = new Map()
const runId = Date.now().toString(36).slice(-5)
// KINDS=rest,tool limits the run; REST has nothing to warm.
const kinds = (process.env.KINDS ?? 'rest,tool,stored,adhoc,mcp').split(',')
const variants = kinds.flatMap((kind) => (kind === 'rest' ? ['0'] : ['0', '1']).map((warm) => [kind, warm]))

function tail(name) {
  const child = spawn('pnpm', ['exec', 'wrangler', 'tail', name, '--config', config, '--format', 'json'], { stdio: ['ignore', 'pipe', 'ignore'] })
  let buffer = ''
  child.stdout.on('data', (chunk) => {
    buffer += chunk
    for (let end; (end = buffer.indexOf('\n}\n')) >= 0; buffer = buffer.slice(end + 3)) {
      const event = JSON.parse(buffer.slice(buffer.indexOf('{'), end + 2))
      const url = event.event?.request?.url
      const tag = url && new URL(url).searchParams.get('tag')
      if (tag) cpu.set(tag, { ms: event.cpuTime, outcome: event.outcome })
    }
  })
  return child
}

async function variant(kind, warm) {
  // A name that was just deleted keeps answering 404 for a while, so every run uses new ones.
  const name = `itineraries-spike-${kind}-${warm}-${runId}`
  const site = base.replace(/^https:\/\/[^.]+/, `https://${name}`)
  const samples = []
  let watch
  try {
    for (let round = 0; round < rounds; round += 1) {
      for (const size of round < 2 ? ['m-small', 'm-large'] : ['m-small']) {
        const build = `${kind}${warm}${size}${round}`
        await wrangler('deploy', '.bench/index.js', '--no-bundle', '--name', name, '--secrets-file', secretsFile, '--var', `WARM:${warm}`, '--var', `BUILD:${build}`)
        if (!watch) {
          watch = tail(name)
          await sleep(5000)
        }
        let boot
        for (let hits = 0, i = 0; hits < 4; i += 1) {
          if (i > 80) throw new Error(`${name}: the new version never answered`)
          const tag = `${build}b${i}`
          const live = await fetch(`${site}/build?tag=${tag}`).then((r) => r.text(), () => '') === build
          if (live) boot ??= tag
          hits = live ? hits + 1 : 0
          await sleep(300)
        }
        samples.push({ size, phase: 'boot', tag: boot, status: 200 })
        for (let n = 0; n <= LATER; n += 1) {
          const tag = `${build}n${n}`
          const response = await client(site, secret, 'p0', tag)[kind](size)
          await response.arrayBuffer()
          samples.push({ size, phase: n === 0 ? 'first' : 'later', tag, status: response.status })
          await sleep(GAP)
        }
      }
    }
    await sleep(4000)
  } finally {
    watch?.kill()
    await wrangler('delete', '--name', name, '--force').catch(() => {})
    // Wrangler can report an error after the Worker is gone, so ask the address itself.
    await sleep(2000)
    if ((await fetch(`${site}/build`).catch(() => null))?.ok) console.error(`Still answering, check that it was deleted: ${name}`)
  }
  return { kind, warm, samples }
}

await wrangler('deploy', '--dry-run', '--outdir', '.bench')
const settled = await Promise.allSettled(variants.map(([kind, warm]) => variant(kind, warm)))
const rows = []
for (const result of settled) {
  if (result.status === 'rejected') {
    console.error('FAILED', String(result.reason.stderr || result.reason).slice(0, 600))
    continue
  }
  const { kind, warm, samples } = result.value
  for (const size of ['m-small', 'm-large']) {
    const row = { kind, size, warmed: warm === '1' }
    for (const phase of ['boot', 'first', 'later']) {
      const mine = samples.filter((s) => s.size === size && s.phase === phase)
      const seen = mine.map((s) => cpu.get(s.tag)).filter(Boolean)
      const ms = seen.map((s) => s.ms).sort((a, b) => a - b)
      row[phase] = `${ms[Math.floor(ms.length / 2)]} (max ${ms.at(-1)}, n ${ms.length}/${mine.length})`
      row.bad = [...(row.bad ?? []), ...mine.filter((s) => s.status !== 200).map((s) => s.status), ...seen.filter((s) => s.outcome !== 'ok').map((s) => s.outcome)]
      if (phase === 'first') row.firstAll = ms.join(' ')
    }
    rows.push({ ...row, bad: row.bad.join(' ') })
  }
}
console.table(rows)
if (settled.some((r) => r.status === 'rejected')) process.exitCode = 1
