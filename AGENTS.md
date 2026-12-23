# Agent instructions

- Never commit hostnames, client ids, account ids, database ids or other deployment details. The
  identity provider is "the identity provider". Use `*.example.test` hosts in tests and docs.
- Keep Cloudflare-specific code at the edges, so trip, merge, email and AI code stays plain
  TypeScript that also runs on Node with SQLite.
- Remove confirmation numbers and prices a viewer may not see when data is loaded, before any
  GraphQL resolver, REST response or MCP tool sees it.
- No dynamic code generation: Workers refuse it.
- Use pnpm with the committed lockfile. Changes to `main` go through a pull request.
