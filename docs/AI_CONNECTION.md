# Connecting an AI app

A person can let their own AI app (Claude, ChatGPT, Meta AI or another that speaks MCP) act for them.
They paste the address shown in Settings, `<APP_URL>/api/v1/mcp`, sign in, and approve what it may do.
Settings lists the apps that are connected and disconnects them all.

| What | Where |
| --- | --- |
| The operations, their scopes, input and output | `App\Api\V1\Operations` |
| MCP (Streamable HTTP) | `POST /api/v1/mcp` |
| REST | `/api/v1/*`, described by `GET /api/openapi.json` |
| Scopes | `App\Api\V1\Scopes` |
| Tokens | this application's own OAuth server (`bherila/auth-laravel`'s agent preset, on Passport) |
| Tests | `tests/Feature/Api` |

## Adding an operation

Declare it once in `Operations` and write its handler. The route, the OpenAPI entry and the MCP tool
come from the declaration. A tool runs its own REST route inside the MCP request
(`App\Api\V1\Mcp\RunOperation`), so both have the same scopes, validation, rights and limits.

- Handlers are thin: they use the website's Form Requests and domain classes. Input schemas are made
  from the Form Request's rules (`Schema::fromRules`).
- Plans leave only through `PlanPresenter`, as everywhere.
- A new write uses the `api-writes` limit, or its own if it sends mail, calls an AI service or notifies.
- Whatever changes plans, or removes a traveler, may email the people on a ride, so it also shares the website's `ride-news` limit.
- `comments.create` emails the others on the trip, so it shares the website's `comments` limit.
- No operation returns a trip's private address or a person's reply address: whoever holds one can post mail.
- Every operation is a tool. There is no way to run code, and nothing here shares or deletes a trip.
- The website does not use this API: it has its own routes and a session, which this API refuses.

## Who is going

`travelers_create`, `travelers_update` and `travelers_delete` add, change and remove the people on a trip, and
`trips_get` lists them. A traveler is only a name: adding one lets nobody open the trip and emails nobody.
Giving people access stays with a person, under **People** on the trip's page, where an invitation can be linked to
a traveler who is already there.

- `you` says that the new traveler is the person the app acts for. For a new trip, `traveler` in `trips_create` does that.
- Removing someone also deletes the plans, parts and open items that are only for them. That may email people
  about a ride, so it shares the `ride-news` limit. It does not take away their access.

## Several plans at once

`plans_save` (`PATCH /api/v1/trips/{trip}/plans`) adds or changes 1 to 20 plans on one trip. One with an
`id` is changed as `plans_update` would; one without is new. `App\Domain\Plans\SavePlans` saves them in
order in one transaction, through `SavePlan`, so a ride still follows its flight.

- If any plan is wrong, nothing is saved. The answer lists every mistake under `plans.<index>.<field>`,
  counted from 0, and in words as "Plan 2: ...", counted from 1.
- An id that is not on the trip gets one answer, whether or not the plan exists on another trip.
- It counts as one write, and has its own limit of 10 a minute.
- There is no way to delete several plans at once: a deletion cannot be undone.

## Parts of a trip

`parts_create`, `parts_update` and `parts_delete` add, change and remove a part, and `trips_get` lists them. A plan's
`part_id` is only the part someone chose for it. It is usually null, and then its days and people say, by
the rules in [ITINERARY.md](ITINERARY.md). An app should send it only when those would be wrong.

## Not decided yet

`open_items_create`, `open_items_update` and `open_items_delete` keep what nobody has decided, and `trips_get` lists
it. That is the place for a plan without a date. A plan sent with `decides`, the item's id, settles it for the
people the plan is for.

## Flights

A flight that an app adds has to name its airports by code and be in their time zones
(`App\Domain\Plans\Airports`). Otherwise nothing is saved, and the answer says which field is wrong and
what the airport's time zone is.

- Codes are saved in capitals. An arrival time zone that was left out is the airport's.
- Another zone with the same clock at that moment will do, such as America/Toronto for EWR.
- A change is checked only where it changes the kind, an airport or a time zone, so an older flight can
  still get a note.
- An app that does not know the airport leaves it out.
- `emails_save_bookings` corrects the time zone instead, as the site's own reader does.

## Request history

Each request that reaches the authenticated MCP controller gets one private history entry. A
tool's outcome records the status of its internal operation, since HTTP 200 can also carry a tool
error. A call refused before that step records `not_dispatched` and the transport status.
Protocol requests and unknown tools leave only metadata. REST calls do not create a second copy.

For a trip the person can access for this operation, the encrypted payload keeps the arguments
declared by the tool schema, including the proposed plans when validation fails. Lists are capped
at 100 entries. A validation failure records the field names. Saved plans record their ids in
order. The history excludes protocol headers, session ids and response bodies. It is never served
to a connected app.

Settings lets people delete their own diagnostic history. Deleting a trip also removes its
entries. The daily cleanup removes entries after 12 months.

## Tokens

- REST and MCP are separate resources. A token for one is refused by the other. An app that does not
  say which it wants gets MCP when it asks for `mcp:use`, and REST otherwise.
- A 401 names the endpoint's own metadata document, which is how an app finds the sign-in page.
- An app registers itself (`POST /oauth/register`). One that has not been used for 30 days is deleted.
- A refresh token works once. Using one twice ends that connection.
- Someone who cannot sign in cannot use a token either (`UserCredentialOwnerPolicy`).
- `routes/console.php` deletes unused apps, old refresh token records and expired tokens each day.

The consent page's Content-Security-Policy admits two more things, on that page only: the approved
app's callback in `form-action`, because Chromium checks it on the redirect after the form is sent, and
the hash of the page's own style (`App\Csp\OAuthConsentRedirect`).

## Forwarded emails

`emails_list` names the emails nobody has read yet, `emails_get` gives the text of one, and
`emails_save_bookings` saves what the app read in it, through the same `SaveBookings` as the site's own
reader. It can be undone on the trip's page. If saving fails, the email stays as it was. Only people who
can edit the trip can use these. An email's text always comes with a warning that it is data; see
[SECURITY.md](../SECURITY.md). PDF attachments are named but not included.

## Setting it up

Passport signs tokens with a key pair, in `PASSPORT_PRIVATE_KEY` and `PASSPORT_PUBLIC_KEY` (PEM, on one
line with `\n`, in double quotes). `deploy.yml` refuses to deploy without them. Changing them
disconnects every app. `OAUTH_SERVER_ENABLED=false` turns the sign-in for AI apps off.

A proxy in front of the site must let programs reach `/api/v1/mcp`, `/oauth/*` and `/.well-known/oauth-*`
without a browser challenge.
