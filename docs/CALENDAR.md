# Plans in a calendar app

Everyone who can open a trip can make a private address for it (Calendar on the trip's page) and subscribe to it in Apple, Google or any other calendar that reads iCalendar (RFC 5545). `App\Domain\Trips\CalendarFeed` writes it and `App\Domain\Trips\CalendarLink` decides who has one.

## What is in it

- Someone who is traveling gets their own plans and those for everyone. Someone who is not gets every plan.
- **Never confirmation numbers, prices or notes**, also for someone who sees them on the page: a calendar app cannot sign in, and may share what it reads. Notes are left out because people write door codes and booking numbers in them.
- A flight, train or drive says its route in the title. Each plan links to the trip's page.
- Times are in UTC, so a calendar shows them in the time zone it is in. A plan without a time, or a stay without a check-out time, takes whole days.
- Stays and rental cars do not mark someone as busy.

## The address

`/api/calendars/<token>.ics` works without signing in, for whoever has it. The token is 160 random bits, kept encrypted, and looked up by its hash. It belongs to one person on one trip.

It stops when they make a new one or turn it off, leave the trip, or may no longer sign in. What a calendar app read before stays there until it looks again.

The app asks calendars to look again every hour. Google Calendar decides for itself and can take a day.
