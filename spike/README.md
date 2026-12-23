# Platform tests

A throwaway Worker that answers two questions before the app is built.

1. **Does GraphQL fit in the free plan's 10 ms of CPU per request?** It loads a merged view from D1
   and serves it as REST, as a stored GraphQL query, as a free-form query, and as a free-form query
   through MCP. `scripts/bench.mjs` compares the CPU time Cloudflare reports for the first request in
   a fresh isolate and for later ones, with and without warming GraphQL while the Worker starts.
   Rule: first requests under about 5 ms, use GraphQL on the free plan; 5 to 10 ms, too close;
   over 10 ms, it needs the paid plan.
2. **Does the mail provider deliver inbound email to a Worker?** `POST /inbound` records only the
   shape of each delivery, never addresses, subjects or bodies.

## Results (2026-12-22)

CPU milliseconds for a family-sized view (5 trips, 60 plans): median, with the highest in brackets.
Samples are few and the log stream dropped some, so read these as rough.

| Route | First request | Later requests |
|---|---|---|
| REST | 5 (9) | 2 (7) |
| MCP, ordinary tool | 14 to 23 (23) | 3 to 5 (26) |
| MCP, ordinary tool, warmed at startup | 10 (14) | 4 (14) |
| GraphQL, stored query, warmed | 8 (12) | 6 (18) |
| GraphQL, free-form query, warmed | 12 (14) | 11 (23) |
| GraphQL through MCP, warmed | 23 (31) | 18 (24) |

Requests over 10 ms were not refused during the test, but the documented limit is 10 ms. GraphQL
does not fit the free plan. REST pages do. MCP is over or at the limit even without GraphQL.

Inbound email works on the mail provider's free plan: a message with a PDF arrived in under a
minute, with a token for downloading the attachment.

Not covered: the real sign-in service, the agent OAuth library and its KV reads. They add CPU time
to MCP requests, so read the MCP numbers as a lower bound.

## Run it locally

```bash
pnpm install
cp .dev.vars.example .dev.vars   # then fill in random values
pnpm exec wrangler d1 migrations apply itineraries-spike --local
node scripts/seed.mjs > /tmp/seed.sql && pnpm exec wrangler d1 execute itineraries-spike --local --file /tmp/seed.sql
pnpm dev
SPIKE_SECRET=… INBOUND_TOKEN=… pnpm smoke
```
