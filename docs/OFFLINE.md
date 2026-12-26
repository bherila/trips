# Without a connection

Trips can be installed (`public/manifest.json`) and works without a connection once someone has signed in and opened it. They can read their trips, add, change and delete plans, and comment. Everything else needs the server: new trips, people, trip details, the parts of a trip, what is not decided yet (but a new plan can settle it), arranging rides, calendar links, the share link, forwarded email, flight status and maps.

## Reading

- `resources/js/worker.js` is the service worker, served from `/sw.js`. It handles page views and built assets. It shows the saved trip if the connection fails, the server returns 408, 429 or 5xx, or the page takes more than four seconds to arrive. A 200 response must contain the Trips layout marker. This keeps Wi-Fi login pages from replacing saved trips. A 403 or 404 still removes a trip. It marks a copy with `data-kept-at` on `<html>`, and the page says how old it is.
- `offline/keep.ts` decides what is on the device: the list, every trip in progress or upcoming, past trips that were opened there (40 trips at most), and every built file. It runs when a page opens, at most every ten minutes or after a release.
- `GET /offline/state` tells the browser who is signed in, gives it a CSRF token, and lists the trips it may keep. Only a complete answer can remove copies of other trips. A failed or stalled check puts the app offline after at most four seconds. While the page is visible it tries again every 30 seconds.
- One part of a trip (`?part=`) is shown from the page of the whole trip, so there is no copy of its own.
- After the connection is back, a page that was a copy refreshes itself in place, with the plans and the comments. A comment being typed stays.

## Changing

A change that cannot be sent waits in `localStorage` (`offline/waiting.ts`) and is shown in the itinerary as "Waiting to be sent". It is sent when the connection is back, in the order it was made (`offline/sync.ts`, `offline/send.ts`). Several changes to one plan are one change. A Wi-Fi sign-in page cannot acknowledge a change. Trips expects a plan version, a comment ID or an empty 204 response for deletion.

**Nothing is added twice.** The browser chooses the ULID of a new plan. When the answer got lost and it is sent again, `SavePlan` returns the plan that is already there. The browser then sends the same plan as the first time, and what was edited since as a change to it. A comment's id goes into `comments.source_key`.

**Nobody's change is lost silently.** Whoever may change a plan gets its version, a hash of what the form shows (`PlanVersion`). A change sent with an older version is refused with 409 and the plan as it is now. The browser then puts the two together (`offline/changes.ts`):

- Different parts: both are kept, without asking.
- The same part: the person chooses. Dates, times and time zones are one part, and so are price and currency.
- They deleted a plan that someone else changed, or changed one that was deleted: they choose too.

A request without a version, such as from the REST and MCP API, is saved as before.

What the server refuses, for example because the person may no longer change the trip, stays on the device with the reason until they try again or discard it.

## What stays on the device

Saved pages contain what the person can see, including confirmation numbers and prices, and are not encrypted beyond what the device does. They stay readable after the session ends, because nobody can sign in without a connection. Signing out warns about unsent changes and waits up to six seconds for Trips to confirm local sign-out before clearing the saved pages and the confirmed changes. If the answer is lost, the session may have ended but the copies stay on the device. Reload Trips with a connection to check. A queue changed by another tab during sign-out stays for the next sign-in. A page that was asked for before that and arrives later is not saved (`generation` in `offline/keep.ts`). So does someone else signing in, for the pages. Someone removed from a trip keeps their copy until that device next connects.

Safari deletes the data of a site that was not used for about a week, but not that of an installed app. An installed app on an iPhone has its own sign-in.

## Before a flight

The trip list and each itinerary show **Available offline** once a service worker controls the page and this device holds the trip, the list, the offline page and every required build file. Use **Download for offline use** to include an older trip. Explicit downloads take priority within the 40-trip limit, most recent first. **Sync now** checks the session and retries queued writes. The displayed sync time records the last successful check with no pending automatic writes. Conflicts still need a decision.

In a saved trip, **Travel documents on this device** accepts PDF, PNG and JPEG copies up to 20 MB. They stay in a separate device cache, scoped by account and trip, and never go to the server or to other travelers. Keep originals elsewhere. Signing out, switching accounts or losing access removes local copies on the next successful check. The browser can evict them, like the itinerary itself. Email attachments are read transiently during import and are never copied here automatically.

CI runs `node tests/browser/airplane.mjs` in Chromium against the production bundle on a disposable local origin. It covers an explicit download, a reload without a network, a portal, stalled response bodies, sign-out failure, an expired session and reconnection.
