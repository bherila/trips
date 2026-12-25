import * as React from 'react';

import { joinNames } from './days';
import { tidy } from './offline/changes';
import { listed, type Question } from './open';
import type { ItineraryData } from './types';

interface NotDecidedProps { data: ItineraryData; canEdit: boolean }

/** What is not decided yet on this page. Its buttons are handled by PageActions. */
export function NotDecided({ data, canEdit }: NotDecidedProps) {
  const open = React.useMemo(() => listed(data), [data]);
  if (open.length === 0) return null;

  return (
    <section className='mt-8'>
      <h2 className='text-lg font-medium'>Not decided yet</h2>
      <ul className='mt-3 grid gap-2 md:grid-cols-2'>
        {open.map((one) => <li key={one.key} className='open-card'><OpenCard one={one} lanes={data.lanes} canEdit={canEdit} /></li>)}
      </ul>
    </section>
  );
}

function OpenCard({ one, lanes, canEdit }: { one: Question; lanes: ItineraryData['lanes']; canEdit: boolean }) {
  const { item, car, people } = one;
  const names = lanes.filter(({ id }) => people.includes(id)).map(({ name }) => name);

  return (
    <>
      {lanes.length > 1 && <div className='text-sm'>{names.length === lanes.length ? 'Everyone' : joinNames(names)}</div>}
      <div className='font-medium break-words text-foreground'>{one.title}</div>
      {one.notes !== null && <div className='text-sm break-words whitespace-pre-line text-muted-foreground'>{one.notes}</div>}
      {canEdit && (
        <div className='flex flex-wrap gap-x-4'>
          {item !== null && (
            <>
              <button type='button' className='plan-edit' data-action='decide' data-id={item.id} data-date={one.part?.starts_on ?? ''} aria-label={`Decide: ${one.title}`}>Decide</button>
              <button type='button' className='plan-edit' data-action='edit-open' data-id={item.id} aria-label={`Edit: ${one.title}`}>Edit</button>
            </>
          )}
          {car !== null && <button type='button' className='plan-edit' data-action='edit-plan' data-plan={JSON.stringify({ ...tidy(car.plan), id: car.plan.id, follows: car.plan.follows })} data-version={car.version ?? ''}>Choose who</button>}
        </div>
      )}
    </>
  );
}
