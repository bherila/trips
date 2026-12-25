import { addDays, moment } from './legs';
import type { Plan } from './types';

/** Airlines by the name people type, without "Airlines" or "Airways", and the code their flights carry. */
const AIRLINES = new Map(Object.entries({
  'aer lingus': 'EI', 'aeromexico': 'AM', 'air canada': 'AC', 'air china': 'CA', 'air france': 'AF', 'air india': 'AI', 'air new zealand': 'NZ',
  'alaska': 'AS', 'all nippon': 'NH', 'allegiant': 'G4', 'american': 'AA', 'ana': 'NH', 'asiana': 'OZ', 'austrian': 'OS', 'avianca': 'AV',
  'breeze': 'MX', 'british': 'BA', 'cathay pacific': 'CX', 'china': 'CI', 'china eastern': 'MU', 'china southern': 'CZ', 'copa': 'CM',
  'delta': 'DL', 'easyjet': 'U2', 'emirates': 'EK', 'etihad': 'EY', 'eva': 'BR', 'finnair': 'AY', 'frontier': 'F9', 'hawaiian': 'HA',
  'iberia': 'IB', 'icelandair': 'FI', 'japan': 'JL', 'jetblue': 'B6', 'klm': 'KL', 'korean': 'KE', 'latam': 'LA', 'lot': 'LO', 'lufthansa': 'LH',
  'norse atlantic': 'N0', 'norwegian': 'DY', 'porter': 'PD', 'qantas': 'QF', 'qatar': 'QR', 'ryanair': 'FR', 'sas': 'SK', 'scandinavian': 'SK',
  'singapore': 'SQ', 'southwest': 'WN', 'spirit': 'NK', 'sun country': 'SY', 'swiss': 'LX', 'tap': 'TP', 'tap air portugal': 'TP', 'thai': 'TG',
  'turkish': 'TK', 'united': 'UA', 'virgin atlantic': 'VS', 'volaris': 'Y4', 'vueling': 'VY', 'westjet': 'WS',
}));

/** Days before a flight that its page starts to be of use. */
const DAYS_BEFORE = 3;

function code(airline: string): string | null {
  if (/^(?=.*[A-Z])[A-Z0-9]{2}$/.test(airline)) return airline;

  return AIRLINES.get(airline.toLowerCase().replace(/\b(air ?lines?|airways|flight)\b/g, '').trim()) ?? null;
}

/** "UA 649", however the title writes it. Null when it does not say, or the airline is not known. */
export function flightNumber({ kind, title, provider }: Plan): string | null {
  const [, name, number] = (kind === 'flight' && /^(.*?)\s*#?(\d{1,4})$/.exec(title.trim())) || [];
  if (name === undefined) return null;
  // "UA 649", "United 649", or "Flight 649" with the airline in its own field.
  const airline = code(name) ?? code(provider ?? '');

  return airline === null ? null : `${airline} ${Number(number)}`;
}

/**
 * Where to look up whether a flight is on time, near its day: its page for that day on FlightStats, which
 * is free and needs no key. The link says only the flight and its date.
 */
export function statusUrl(plan: Plan, now = Date.now()): string | null {
  const [airline, number] = flightNumber(plan)?.split(' ') ?? [];
  if (airline === undefined
    || now < moment(addDays(plan.start_date, -DAYS_BEFORE), '00:00', plan.start_zone)
    || now > moment(addDays(plan.end_date ?? plan.start_date, 2), '00:00', plan.end_zone ?? plan.start_zone)) return null;
  const [year, month, date] = plan.start_date.split('-').map(Number);

  return `https://www.flightstats.com/v2/flight-tracker/${airline}/${number}?year=${year}&month=${month}&date=${date}`;
}
