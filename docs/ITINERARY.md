# The itinerary

What a trip's page shows, and the rules behind it. Change these rules and the code together.

## Who does what

| Where | Decides |
|---|---|
| `App\Domain\Trips\Itinerary` | What there is to show: plans the person may see (through `PlanPresenter`), who is there when, and where a ride could go or is missing |
| `resources/js/trips/days.ts` | Where it goes: days, columns, who shares a column, red-eyes. Plain functions with no page, tested in `tests-ts/trips/itinerary.test.tsx` |
| `resources/js/trips/parts.ts` | Which part of the trip a plan is in, and who is on which part on which day. Tested in `tests-ts/trips/parts.test.tsx` |
| `resources/js/trips/open.ts` | What is not decided yet, and for whom. Tested in `tests-ts/trips/open.test.tsx` |
| `resources/js/trips/card.ts`, `flights.ts` | What a card says: times, length, places, price, and which flight it is. The server only adds what people call the time zones, because browsers do not know them all. Tested in `tests-ts/trips/card.test.ts` |
| `resources/js/trips/Itinerary.tsx`, `TripParts.tsx`, `NotDecided.tsx` | How it looks |

The server puts the itinerary in the page's `data-props`. The browser lays it out, so the days need JavaScript. Private details never leave the server, so nothing in the browser hides them.

The same page, without anything to change it, opens for anyone with the trip's link ([SHARING.md](SHARING.md)).

## Days

- A plan is on the local date of the place where it starts.
- Days without plans between two others are one entry: "Mon to Wed, Nothing planned".
- Within a day, plans are in order of time. One without a time comes first.
- A trip's own dates follow its first and last plan, or its parts where those go further, unless someone sets them (`TripDays`).

### Filtering the days

These controls change the day-by-day view on this page, even offline. The parts overview, open questions and forms keep the whole trip. On a fresh visit, all travelers are selected and past plans are hidden.

- **Show past plans** brings back completed plans and their ride prompts. A timed plan drops out at its end, or at its start when there is no end. A date without a time counts through that day in its own time zone. The page checks each minute and when it comes back into view.
- **Travelers** lets you hide individual columns and plans. Plans for any selected person stay visible. A plan for everyone always passes this filter. With one person selected, the days become a list. A link for one traveler already selects them.
- **Only while I’m there** uses the dates and, where known, arrival and departure times of the traveler linked to your account. A stay overlapping that window or a flight on either boundary stays visible. The option only appears when your own dates or times are known, never on a public share link.
- Hiding plans leaves their role in joining columns and assigning parts intact. **Show all plans** clears the filters when nothing matches, keeping the part or traveler whose page you opened.

### Red-eyes

A flight, train or drive that arrives on a later local date than it leaves is on both days:

- **The day it leaves** has its card, with everything about it, and the place for a ride there.
- **The day it arrives** has a short card, "6:59 AM EST, United 649 lands at EWR", and the place for a ride from there.

A flight that arrives on the same date, or the date before across the date line, is one card on the day it leaves, with both rides around it.

## Parts

A trip can have parts: stretches of it, such as a city or a drive, each with its own days and people. They are optional, and a trip without any looks as if there were no such thing. There is one level: a part has no parts.

- A part needs only a name. It has both days or neither, and up to 20 make a trip. No people named means everyone, as with a plan.
- Parts may overlap, and usually do on the day people move on. Plans can be outside every part, and a part can be empty.
- People who can edit the trip add and change parts, on the page or through an AI app. That needs a connection. Removing one leaves its plans on the trip. A part only for someone who leaves the trip goes with them, because without them it would be for everyone.

### What the page shows

- **The whole trip** has a card for each part (its days, its people and what is planned in a line), who is where, and then all days as they are without parts.
- **Who is where** has a row for each person and a column for each day. A day that is in two of someone's parts is the later one's. Someone who lands after their part began is there from then. After four parts the colours come back, and then each part has a number too.
- **One part** (`?part=<id>`) has only its plans and people. Whoever came together before it began still shares a column. The browser opens it without a new page, so the server ignores the address, and the copy kept for use offline is always the whole trip.
- `?traveler=<id>` shows one person's plans for the whole trip.

### Which part a plan is in

Its days and people say, so nobody has to sort plans. The plan touches the days of the part, and someone it is for is on it, or nobody is named on the trip yet. If that is so for several parts, the first of these that differs decides:

1. The part has the day the plan begins, so a car kept for two cities is in the first. For a flight, train or drive it is the day it arrives, so a red-eye is where it lands.
2. It shares the most days, so a stay is where its nights are.
3. More of the plan's people are on it.
4. Fewer others are on it, so the drive on for some is not in the part for everyone.
5. It begins later: what is new that day is where people go.

Someone can choose another part in the plan's form. A choice is saved only when it is not what the rules say, so that a plan otherwise moves with its dates. A plan added on a part's page starts with that part's people and first day, and stays in it whatever its dates.

### Who is there when

- Someone's own dates come first. Then their parts say: from the first day of their first part to the last day of their last. What they have for themselves before or after counts too, such as a flight the day before. Flights and trains narrow it, as they do without parts.
- So people without a flight yet are there only for their parts, and the page says rightly when everyone is together.
- Parts cannot say it while one of someone's own has no dates, or when every part is for everyone. The trip's days then count, as without parts.
- Someone's only flight is the one home when it is nearer the end of their parts than the beginning.

## Not decided yet

Something nobody has decided, such as where to stay, how someone gets there or whether to stop on the way, is an open item (`App\Domain\Trips\OpenItems`). It is not a plan: it has no date, so nobody has to make one up, and it is not in the calendar. It changes nothing about who is there when.

- It has a name, and if someone knows them a kind of plan, a part of the trip, people and notes. No people named means everyone on its part, or on the trip. A trip has up to 50.
- People who can edit the trip add one with "Not decided yet" in the form for a new plan, which keeps what they typed. Changing and removing it needs a connection too.
- A rental car that names several renters is listed as well. Choosing one of them settles it.
- `resources/js/trips/open.ts` decides what is listed where. The whole trip's page lists what is in no part, and the cards of the parts name the rest. A part's page lists its own, and `?traveler=<id>` what is that person's.
- **Who is where** shows someone's bar with a dashed edge while a flight, train or drive for them to that part is open and they have none on the trip.

**Decide** opens the form for a new plan with what is known. Saving it settles the item for the people the plan is for, and it stays open for the others, so that people can book one by one. A plan for everyone settles it for everyone. That also works without a connection: the plan carries the item's id as `decides`, which the server does not keep. An item that is gone by then is no reason to refuse the plan. If an open item is only for someone who leaves the trip, it goes with them. If its part is removed, it stays open for that part's people. A forwarded booking does not settle anything by itself.

## Columns

A trip with one traveler is a list. With more, people have columns from 768 px, and on a phone it is one list with names on each plan. `?traveler=<id>` shows one person's plans as a list.

- A plan for several people goes across their columns when those are neighbours. If not, it is in the first of them and says who it is for.
- Columns are ordered so that this happens as often as possible, for up to 6 people. Above that they keep the order in which people were added.
- A tinted column means that someone in it is there at that moment.

### People who travel together share a column

This comes from flights, trains and drives only. Nobody has to say it. Below, a journey is any of the three.

- **Together**: their latest journey is the same one. Before anyone's first, that first one counts.
- **Booked separately**: two plans are the same flight or train when the number, the day it leaves and both places are the same. "United 649" and "UA 649" are the same number, and "EWR" and "Newark (EWR)" the same place. Both plans stay, each with its own card and confirmation number. A plan that does not say all of that is only the same as itself. So is a drive: two cars may set out together.
- **Split up**: from the start of the day on which one of them takes a journey without the other.
- **Join**: from the start of the day on which they take one together. If either of them also takes another that day, as when they meet at a connection, it is from the next day: until then they keep their own columns, and the flight they share goes across both.
- **Back from a side trip**: someone whose journey ends where the side trip began is with the others again from the next day. The two places have to be written the same way, so leaving from JFK and coming back to LGA does not count.
- Someone without a journey has their own column. A shared rental car or ride does not put people together.
- A plan for only some of the people in a column stays in that column and says whose it is. It does not split them.

### The names above the columns

They are at the top, and again only when **both** are true: it is a new day, and the columns are not those of the day before. They never change in the middle of a day. On days with nothing planned the old columns stay, and the names come with the next plan.

At the top each column also has where its people come from and their dates, once if they are the same and for each person if not. On a phone the names are only at the top.

## Flight, train and drive cards

- The two places are side by side with the time under each and the length of the journey between them. In a narrow column they are under each other.
- Time zones show only when the two differ, and the arrival date only when it is another day.
- One that does not say both places shows its times and place as a line of text.

### Drives

A drive is people on the trip driving themselves from one part of it to another, such as Denver to Aspen. It has its own kind, because a ride is a taxi, a pick-up or public transit, and a rental car is a booking with a pick-up and a return.

- Each car is a drive of its own, for the people in it. Those staying overnight on the way add one drive for each day.
- It decides who shares a column. It does not decide who is there when, nor whether someone's only flight is the one home: that is from flights, trains, parts and people's own dates.
- Nobody needs a ride to or from it. One that starts soon after a flight lands, or before one leaves, is the ride from or to the airport for those in it.
- Without a name of its own it is called "Drive to" and its destination. From and To suggest the places of the trip's other journeys, so that they are written the same way.
- An email cannot confirm a drive, so the reader does not look for one.

### Who rents a car

A rental car can say which travelers rent it. More than one means that it is not decided, and the card says so: "Rented by Katherine or Jack, not decided yet". It is separate from who the car is for. A traveler who leaves the trip is no longer named.

### Flight status

A flight links to its page for that day on FlightStats, which is free and needs no key (`resources/js/trips/flights.ts`). The link has only the airline code, flight number and date.

- It is there from three days before the flight until the day after it lands.
- The title has to end in a flight number, as in "United 649" or "UA 649". The airline can also be in its own field.
- An airline that is not in the list there needs its code in the title. Without a known airline there is no link.
- When one flight number has several legs on a day, FlightStats may open on another leg.

## Rides

Every flight or train has a place for a ride to it and from it, except at a connection of less than 8 hours. People on the same flight share it.

| Choice | Kept as |
|---|---|
| Someone on the trip | The driver is a traveler on the ride |
| Public transit, with an optional line or route of up to 64 characters | Provider "Public transit", or "Public transit: AirTrain, then NJ Transit" |
| Rideshare or taxi | Provider "Rideshare" |
| Someone else | Their name as the provider |
| No ride needed | A mark on that end of the flight |

- A ride starts 2 hours 45 minutes before departure or 25 minutes after arrival. It moves with the flight until someone sets its time. While the flight has no time, the ride moves when its day does and has no time either.
- An answer is saved only if the ride is still as the person saw it (`Transfer::version`). Otherwise they are told, and the page shows what is there now.
- The driver and the passengers get an email when a ride is new, changed or gone (docs/MAIL.md).
- Someone who can only view the trip sees just the rides that are missing where the trip is.

## Starting a flight from another

A flight's, train's or drive's card offers up to two buttons to people who can edit (`quick.ts`). Each opens the plan form partly filled in, and nothing is saved until they press Add.

- **Add return flight**: on the last flight someone has, while they are still on the way there: every flight and train before it was a connection of less than 8 hours, and it does not end where they set out. It goes from there to where they set out, for those on the flight who have no way back. Someone's only flight may be the one home: the server tells by the dates and the other plans (`Lane::isHomeward`), and then there is no button. Its day is the trip's last, or empty when that is no later than the flight. The airline is filled in, without the number. After a flight and then a train or drive, the button on the later one only goes back over that.
- **Driving on is not the way back.** Someone who flies to Aspen and later drives to Salt Lake City still has the button on their flight. The new one then leaves from the largest airport in the city their last drive ended in, or from where they landed if that city has none. A drive out and back changes nothing. Whoever ended up somewhere else is left out and gets the button after the others have their flight.
- A drive has **Add return drive** by the same rules, but no button to join it: to ride along, add yourself to the drive.
- **I'm on this flight too**: for a traveler who is not on it, whether by this plan or their own booking. It copies the flight, its times and its airports for them alone, not the confirmation number, price or notes. The two bookings then share a column, as above.

## Time zones and airports

The plan form (`PlanDialog.tsx`, `AirportField.tsx`, `legs.ts`) works out the time zone from the airport.

- A flight's From and To find an airport by any part of its code, city or name. The field shows "SFO - San Francisco"; the plan keeps "SFO". Leaving the field is enough when the text can only mean one airport. Other text is kept, for a place without a code, and the form says to check the time zone.
- Matches come in this order: the code, a city of that name, the start of either, anywhere in them, then in the airport's name. Among those, suggested airports go first and then large ones.
- Before anyone types, the field suggests the airports of the trip's other flights, those most used at that end first, and then those of the person's own recent flights. The browser takes the first from the itinerary. The second come from the server (`RecentAirports`): flights the person added or is on, only on trips they can still open. Someone who can only view the trip gets none.
- A ride and a rental car use an airport code only in capitals ("EWR"), so that "zoo" stays a place. A ride goes by either of its ends. Trains do not: stations have codes that are other places' airports.
- A time zone someone sets stands until they change the place. When its clock is not the airport's, the form says so and offers the right one. That also shows for a saved plan.
- The time zone field takes an airport code too.
- `airports.json` (code and time zone) and `airport-names.json` (code, city, name, country, the large airports first) are static lists made by `scripts/airports/build.py`. The names are fetched only for a flight's form.

The form warns and lets the person decide. Elsewhere `App\Domain\Plans\Airports` checks a flight by the same list:

- The API and AI apps get a mistake for an airport that is not on the list, or a time zone whose clock is not the airport's (see [AI_CONNECTION.md](AI_CONNECTION.md)).
- A flight read in a forwarded email is put on its airports' clocks, because the times in it are local.
