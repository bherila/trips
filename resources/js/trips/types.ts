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
  /** Which traveler the person looking is, if any. */
  me: string | null;
}

export type PlanKind = 'flight' | 'train' | 'lodging' | 'car' | 'ride' | 'event';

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
  follows: boolean;
}

/** One end of a flight or train, and who gets people there or away (App\Domain\Trips\Itinerary::ride). */
export interface Ride {
  plan_id: string;
  edge: 'start' | 'end';
  ride_id: string | null;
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
