# Sharing a trip

There are two ways to show someone a trip:

| | Invite (People) | Share link (Share) |
|---|---|---|
| Who gets in | One person, with an account | Anyone with the link, without signing in |
| What they can do | View and comment, or edit | Only look |
| Who can do it | The trip's owner | Everyone on the trip |

This page is about the share link. `App\Domain\Access\Sharing` and `TripLinks` invite people.

## What the link shows

`/shared/<token>` is the trip's page as it is now: who is going, all plans with their times and places, the parts of the trip and what is not decided yet. One traveler's plans and one part open from it as they do on the trip's own page.

- **Never confirmation numbers, prices or notes**, whatever the owner chose for people who can only view the trip. People write door codes and booking numbers in notes. The notes of things that are not decided are left out too.
- No comments, email addresses, forwarded emails or calendar.
- `App\Domain\Access\Viewer::byLink` is whoever has the link. It can see the trip but not change it, and `PlanPresenter` and `OpenItems` leave out what it may not see.
- Someone on the trip who opens the link while signed in goes to their own page of it.

## Shared with me

The list of trips has a section **Shared with me**, with the trips someone opened by their link while signed in (`App\Domain\Access\SharedWithMe`). Without signing in, the shared page offers to: the trip is on the list after that. Trips they were invited to are not there. Those are among their own trips, with "Shared by" and the owner's name.

- The list gives no access. It only remembers which link was opened, so a trip leaves it when the link is turned off, and a new link is not on it until they open that one.
- **Remove from my list** takes a trip off. Opening the link again puts it back.
- Joining the trip moves it to their own trips.
- The list is kept for use offline, but the shared trips on it need a connection.
- Nobody on the trip is told who opened the link.
- AI apps do not see these trips.

## The link

- A trip has one link or none. Everyone on the trip gets the same one, and anyone of them can turn it off. The next one is a new address.
- The token is 160 random bits, kept encrypted, and looked up by its hash (`App\Domain\Access\ShareLink`).
- It does not expire. It ends when someone turns it off or the trip is deleted. Someone who leaves the trip can still use it until then, and the page says so when they are removed.
- Pages tell browsers and search engines not to keep or list them, and do not pass the address on to other sites. They are not kept for use offline.
- AI apps cannot make or see the link.
