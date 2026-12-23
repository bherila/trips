/** What the server puts in `data-props` (TripController, MergedTripController). */
export interface Person { id: string; name: string }
export interface OwnTrip { id: string; title: string; traveler: string }

export interface TripFields {
  title: string;
  traveler: string;
  destination: string | null;
  starts_on: string;
  ends_on: string;
  show_confirmations: boolean;
  show_prices: boolean;
}

/** Where to forward confirmations, and which AI key reads what this person forwards. */
export interface MailProps { address: string; source: 'own' | 'shared' | null }

export type PageProps =
  | { page: 'index'; myName: string; myTrips: OwnTrip[] }
  | { page: 'settings'; providers: Record<string, string> }
  | { page: 'trip'; id: string; base: string; title: string; trip: TripFields; mail: MailProps | null; isOwner: boolean; companions: Person[] }
  | { page: 'merged'; id: string; base: string; title: string; isOwner: boolean; companions: Person[]; myTrips: OwnTrip[] };

export type PlanKind = 'flight' | 'train' | 'lodging' | 'car' | 'ride' | 'event';

/** App\Domain\Plans\PlanPresenter, the parts a form needs. */
export interface Plan {
  id: string;
  trip_id: string | null;
  merged_trip_id: string | null;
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

export interface Comment { id: number; author: string; mine: boolean; body: string; at: string }

export interface Member {
  id: number;
  name: string;
  email: string | null;
  role: 'owner' | 'editor' | 'viewer';
  pending: boolean;
  invitation: 'sending' | 'sent' | 'failed' | null;
  me: boolean;
}
