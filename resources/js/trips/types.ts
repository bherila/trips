/** What the server puts in `data-props` (TripController). */
export interface Traveler { id: string; name: string }

export interface TripFields {
  title: string;
  destination: string | null;
  /** Null, like the last day, when the plans say. */
  starts_on: string | null;
  ends_on: string | null;
  show_confirmations: boolean;
  show_prices: boolean;
}

/** Where to forward confirmations, and whose AI key reads this person's (App\Domain\Mail\AiSource). */
export interface MailProps { address: string; source: 'own' | 'shared' | 'limit' | 'none' }

/** The AI key for everyone, for an administrator. The key itself never comes back. */
export interface SharedAiKey { provider: string; daily_limit_cents: number }

export type PageProps =
  | { page: 'index'; myName: string }
  | { page: 'settings'; providers: Record<string, string>; shared: SharedAiKey | null }
  | TripProps;

export interface TripProps {
  page: 'trip';
  /** Opened with the trip's link, to look only (docs/SHARING.md). Not there in a trip kept on this device from before there was one. */
  shared?: boolean;
  id: string;
  base: string;
  title: string;
  trip: TripFields;
  /** The trip's days, whether set or taken from its plans. */
  days: { first: string | null; last: string | null };
  mail: MailProps | null;
  isOwner: boolean;
  canEdit: boolean;
  travelers: Traveler[];
  /** The time zone where the trip is, once a flight there is known. */
  zone: string | null;
  /** The airports of this person's own flights, the latest first. A page kept before there were any has none. */
  airports?: string[];
  /** Which traveler the person looking is, if any. */
  me: string | null;
  itinerary: ItineraryData;
}

/** A stretch of the trip, such as a city or a drive (App\Domain\Trips\Parts). */
export interface TripPart {
  id: string;
  name: string;
  /** Null, like the last day, while nobody has said when. */
  starts_on: string | null;
  ends_on: string | null;
  /** By id. None means everyone. */
  travelers: string[];
}

export type PlanKind = 'flight' | 'train' | 'drive' | 'lodging' | 'car' | 'ride' | 'event';

export const KIND_NAMES: Record<PlanKind, string> = { flight: 'Flight', train: 'Train', drive: 'Drive', lodging: 'Place to stay', car: 'Rental car', ride: 'Ride', event: 'Event' };

/** Something nobody has decided yet (App\Domain\Trips\OpenItems). */
export interface OpenItem {
  id: string;
  title: string;
  /** The plan it will be, if that is known. */
  kind: PlanKind | null;
  notes: string | null;
  part_id: string | null;
  /** By id. None means everyone on its part, or on the trip. */
  travelers: string[];
}

/** App\Domain\Plans\PlanPresenter, the parts a form needs. */
export interface Plan {
  id: string;
  kind: PlanKind;
  title: string;
  start_date: string;
  start_time: string | null;
  start_zone: string;
  end_date: string | null;
  end_time: string | null;
  end_zone: string | null;
  start_place: string | null;
  end_place: string | null;
  provider: string | null;
  confirmation: string | null;
  price_cents: number | null;
  currency: string | null;
  notes: string | null;
  travelers: string[];
  /** Who rents the car, by id: several while that is not decided. Not there in a trip kept on this device from before cars had it. */
  renters?: string[];
  /** The part of the trip someone chose for it. Null when its days and people say. */
  part_id?: string | null;
  follows: boolean;
}

/** One end of a flight or train, and who gets people there or away (App\Domain\Trips\Itinerary::ride). */
export interface Ride {
  plan_id: string;
  edge: 'start' | 'end';
  ride_id: string | null;
  /** The answer as it was shown, for the server to notice a newer one. */
  version: string;
  title: string;
  detail: string;
  choice: 'driver' | 'transit' | 'rideshare' | 'other' | 'none' | 'open';
  driver_id: string | null;
  driver_name: string | null;
  /** The line or route, for public transit. */
  route: string | null;
  /** Travelers who are not on that flight. */
  drivers: Traveler[];
}

/** One end of a flight, train or drive on its card (App\Domain\Plans\Leg). */
interface LegEnd { place: string; time: string | null; zone: string | null; day: string | null }

export interface Leg { from: LegEnd; to: LegEnd; duration: string | null }

/** A plan as its card shows it, and the moments it starts and ends in UTC. */
export interface Item {
  plan: Plan & { when: string; route: string | null; price: string | null; can_edit: boolean; renter_names?: string[] };
  /** Null unless it is a flight, train or drive that says both places. */
  leg: Leg | null;
  /** Which flight it is, "UA 649", however the title writes it. Null when it does not say. */
  flight: string | null;
  /** Where to look up whether a flight is on time, near its day. */
  status: string | null;
  ride: Ride | null;
  /** What the plan says, for the server to notice a change made meanwhile. Null for someone who may not change it. */
  version: string | null;
  /** It shows a change that is still on this device (offline/preview.ts). */
  waiting?: boolean;
  starts_at: string;
  ends_at: string | null;
}

/** A place where a ride could go, at one end of a flight or train. */
export interface RideSlot {
  plan_id: string;
  edge: 'start' | 'end';
  text: string;
  open: boolean;
  who: string;
  /** Null when the person looking may not arrange it. */
  ride: Ride | null;
  travelers: string[];
}

/** When someone is there: a moment when their flight says, and always the day if it is known. */
interface Edge { at: string | null; on: string | null }

export interface Lane extends Traveler {
  detail: string;
  from: Edge;
  until: Edge;
  /** Whether the only journey they have is the way home. */
  homeward: boolean;
}

/** App\Domain\Trips\Itinerary, which days.ts lays out by day and column. */
export interface ItineraryData {
  /** In the order people were added. */
  lanes: Lane[];
  /** In the order they start. Not there in a trip kept on this device from before there were any. */
  parts?: TripPart[];
  /** In the order they were added. Not there in a trip kept on this device from before there were any. */
  open_items?: OpenItem[];
  /** In the order they start. */
  items: Item[];
  slots: RideSlot[];
  /** The one traveler to show, or null for everyone. */
  only: string | null;
  /** The one part to show. The page sets it, not the server. */
  part?: TripPart | null;
}

export interface Comment { id: number; author: string; mine: boolean; body: string; at: string }

/** Someone on the trip: a traveler, a person who can open it, or both (MemberController::person). */
/** A link the owner made to bring one person onto the trip. */
export interface TripLink {
  id: number;
  /** Null once someone has used it. */
  url: string | null;
  name: string | null;
  role: 'editor' | 'viewer';
  used: boolean;
  expires_at: string;
}

export interface Person {
  traveler_id: string | null;
  member_id: number | null;
  name: string;
  starts_on: string | null;
  ends_on: string | null;
  email: string | null;
  role: 'owner' | 'editor' | 'viewer' | null;
  pending: boolean;
  invitation: 'sending' | 'sent' | 'failed' | null;
  me: boolean;
}
