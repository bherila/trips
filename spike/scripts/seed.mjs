// Prints seed SQL: a family-sized merged view (m-small) and a large one (m-large). All data is made up.
const out = []
const q = (v) => v === null ? 'NULL' : typeof v === 'number' ? v : `'${v}'`
const row = (table, ...values) => out.push(`INSERT INTO ${table} VALUES (${values.map(q).join(',')});`)
for (let i = 0; i < 12; i += 1) row('people', `p${i}`, `Person ${i}`)
for (const [id, trips, each, comments] of [['m-small', 5, 10, 30], ['m-large', 12, 40, 50]]) {
  row('merged', id, 'Family trip', '2026-12-20', '2026-12-28')
  const plan = (key, trip, n, person) => {
    const day = String(20 + n % 9).padStart(2, '0')
    row('plans', key, trip, id, ['FLIGHT', 'RIDE', 'LODGING', 'EVENT'][n % 4], `Plan ${n}`, `2026-12-${day}T16:00:00Z`, `2026-12-${day}T21:25:00Z`, 'America/Los_Angeles', 'America/New_York', 'EWR', `CODE${n}`, 100 + n)
    row('plan_people', key, `p${person}`)
    row('plan_people', key, `p${(person + 1) % 12}`)
  }
  for (let t = 0; t < trips; t += 1) {
    row('trips', `${id}-t${t}`, `Trip ${t}`, `p${t}`, id)
    for (let n = 0; n < each; n += 1) plan(`${id}-t${t}-${n}`, `${id}-t${t}`, n, t)
  }
  for (let n = 0; n < 10; n += 1) plan(`${id}-s${n}`, null, n, n)
  for (let n = 0; n < comments; n += 1) row('comments', `${id}-c${n}`, id, `p${n % trips}`, 'See you at arrivals. '.repeat(4), `2026-12-20T10:${String(n).padStart(2, '0')}:00Z`)
}
console.log(out.join('\n'))
