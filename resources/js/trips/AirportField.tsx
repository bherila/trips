import * as React from 'react';

import { Autocomplete, AutocompleteCollection, AutocompleteContent, AutocompleteGroup, AutocompleteInput, AutocompleteItem, AutocompleteLabel, AutocompleteList } from '@/components/ui/autocomplete';

import { Field, type FieldProps } from './form';
import { type Airport, airportLabel, findAirports, onlyAirport } from './legs';

/** Codes to offer before someone types, under a heading. */
export interface Suggested { label: string; codes: string[] }

interface AirportFieldProps extends FieldProps {
  /** A code, or whatever else a plan says. */
  value: string;
  onValue: (place: string) => void;
  /** Null until the list is there. The field then takes only what is typed. */
  airports: Airport[] | null;
  suggested: Suggested[];
  placeholder: string;
}

interface Choices { label: string; items: Airport[] }

/** Finds an airport by its code, city or name. It shows "SFO - San Francisco" and its value is "SFO". Other text is kept as it is. */
export function AirportField({ value, onValue, airports, suggested, placeholder, ...field }: AirportFieldProps) {
  /** What is being typed, until it is an airport or the person leaves the field. */
  const [draft, setDraft] = React.useState<string | null>(null);
  const [container, setContainer] = React.useState<HTMLElement | null>(null);
  const byCode = React.useMemo(() => new Map(airports?.map((airport) => [airport.code, airport])), [airports]);
  const chosen = byCode.get(value.trim().toUpperCase());
  const text = draft ?? (chosen ? airportLabel(chosen) : value);

  const choices = React.useMemo<Choices[]>(() => {
    if (draft !== null && draft.trim() !== '') return [{ label: '', items: findAirports(airports ?? [], draft, suggested.flatMap(({ codes }) => codes)) }];

    return suggested.map(({ label, codes }) => ({ label, items: codes.flatMap((code) => byCode.get(code) ?? []) }));
  }, [airports, byCode, draft, suggested]);
  const shown = choices.filter(({ items }) => items.length > 0);

  const choose = (airport: Airport) => {
    setDraft(null);
    onValue(airport.code);
  };

  return (
    <Field {...field}>
      {(props) => (
        <Autocomplete
          items={shown}
          filter={null}
          autoHighlight
          openOnInputClick
          value={text}
          itemToStringValue={airportLabel}
          onValueChange={(next, { reason }) => {
            const airport = reason === 'item-press' ? byCode.get(next.slice(0, 3)) : undefined;
            if (airport) return choose(airport);
            setDraft(next);
            onValue(next);
          }}
        >
          <AutocompleteInput
            {...props}
            className={`${props.className} text-ellipsis`}
            ref={(input: HTMLInputElement | null) => setContainer(input?.closest<HTMLElement>("[data-slot='dialog-portal']") ?? null)}
            placeholder={placeholder}
            maxLength={160}
            spellCheck={false}
            // Typing then replaces what is there.
            onClick={(event) => { if (draft === null) event.currentTarget.select(); }}
            onBlur={() => {
              const airport = draft === null ? null : onlyAirport(airports ?? [], draft);
              if (airport) choose(airport);
              setDraft(null);
            }}
          />
          <AutocompleteContent container={container} className='w-80'>
            <AutocompleteList>
              {({ label, items }: Choices) => (
                <AutocompleteGroup key={label} items={items}>
                  {label !== '' && <AutocompleteLabel>{label}</AutocompleteLabel>}
                  <AutocompleteCollection>
                    {(airport: Airport) => (
                      <AutocompleteItem key={airport.code} value={airport}>
                        <div className='font-medium'>{airportLabel(airport)}</div>
                        {airport.city !== '' && <div className='text-muted-foreground'>{airport.name}, {airport.country}</div>}
                      </AutocompleteItem>
                    )}
                  </AutocompleteCollection>
                </AutocompleteGroup>
              )}
            </AutocompleteList>
          </AutocompleteContent>
        </Autocomplete>
      )}
    </Field>
  );
}
