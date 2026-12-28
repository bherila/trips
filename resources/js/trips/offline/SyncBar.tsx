import * as React from 'react';

import { describe } from './changes';
import { connection, keptAt } from './connection';
import { OfflineTools } from './OfflineTools';
import { resolve } from './send';
import { useStore } from './store';
import { sync } from './sync';
import { type Change, drop, waiting } from './waiting';

const ago = new Intl.RelativeTimeFormat('en', { numeric: 'auto' });

/** "2 hours ago" */
export function since(at: string, now = Date.now()): string {
  const minutes = Math.max(0, Math.round((now - Date.parse(at)) / 60_000));
  if (minutes < 1) return 'just now';
  if (minutes < 60) return ago.format(-minutes, 'minute');
  if (minutes < 48 * 60) return ago.format(-Math.round(minutes / 60), 'hour');

  return ago.format(-Math.round(minutes / 1440), 'day');
}

const VERBS = { add: 'added', edit: 'changed', delete: 'deleted', comment: '' } as const;

const nameOf = ({ what }: Change) => (what.is === 'comment' ? `“${what.text.length > 60 ? `${what.text.slice(0, 60)}…` : what.text}”` : what.body.title);

/** Says when this page is a saved copy, what still has to be sent, and what someone has to decide. */
export function SyncBar() {
  const changes = useStore(waiting);
  const state = useStore(connection);
  const kept = useStore(keptAt);
  const quiet = changes.filter(({ problem }) => problem === null);

  // Styles dim what needs a connection (app.css).
  React.useEffect(() => { document.documentElement.toggleAttribute('data-offline', state !== 'online'); }, [state]);

  return (
    <div aria-live='polite'>
      <OfflineTools />
      {state === 'offline' && (
        <div className='sync-note'>
          <div>
            <span className='font-medium text-foreground'>You’re offline.</span>{' '}
            {kept !== null && kept !== '' && `This is the copy saved ${since(kept)}. `}
            Plans and comments you add or change are sent when you’re back online.
          </div>
        </div>
      )}
      {state === 'signed-out' && (
        <div className='sync-note'>
          <div>
            <span className='font-medium text-foreground'>You were signed out.</span>{' '}
            {quiet.length > 0 ? 'Sign in to send what waits here.' : 'Sign in to see the latest.'}
          </div>
          <a className='btn' href={`/login?redirect=${encodeURIComponent(window.location.href)}`}>Sign in</a>
        </div>
      )}
      {quiet.length > 0 && (
        <details className='sync-note'>
          <summary className='cursor-pointer font-medium text-foreground'>{quiet.length === 1 ? '1 change' : `${quiet.length} changes`} waiting to be sent</summary>
          <ul className='mt-2 w-full space-y-2'>
            {quiet.map((change) => (
              <li key={change.id} className='flex items-baseline justify-between gap-3'>
                <span className='min-w-0 break-words'>{nameOf(change)} {VERBS[change.what.is]}<span className='opacity-80'> · {change.tripTitle}</span></span>
                {!change.tried && <button type='button' className='plan-edit shrink-0' onClick={() => drop(change.id)}>Undo<span className='sr-only'> {nameOf(change)}</span></button>}
              </li>
            ))}
          </ul>
        </details>
      )}
      {changes.filter(({ problem }) => problem !== null).map((change) => <Decision key={change.id} change={change} />)}
    </div>
  );
}

interface DecisionProps { change: Change }

function Decision({ change }: DecisionProps) {
  const { what, problem, tripTitle, names } = change;
  if (problem === null) return null;
  const choose = (choice: 'mine' | 'theirs' | 'drop') => () => {
    resolve(change, choice);
    void sync();
  };
  const title = nameOf(change);

  return (
    <div role='alert' className='sync-note sync-problem'>
      <div className='min-w-0 break-words'>
        {problem.is === 'clash' && what.is === 'delete' && <><span className='font-medium text-foreground'>{title} was changed by someone else</span> after you deleted it. ({tripTitle})</>}
        {problem.is === 'clash' && what.is === 'edit' && (
          <>
            <span className='font-medium text-foreground'>You and someone else both changed {title}.</span> ({tripTitle})
            <ul className='mt-1'>
              {problem.parts.map((part) => <li key={part}>{part}: yours is {describe(what.body, part, names)}, theirs is {describe(problem.theirs, part, names)}</li>)}
            </ul>
          </>
        )}
        {problem.is === 'gone' && <><span className='font-medium text-foreground'>{title} was deleted by someone else</span> before your change arrived. ({tripTitle})</>}
        {problem.is === 'refused' && <><span className='font-medium text-foreground'>{title} was not saved.</span> {problem.message} ({tripTitle})</>}
      </div>
      <div className='flex flex-wrap gap-2'>
        {problem.is === 'clash' && what.is === 'delete' && <><button type='button' className='btn' onClick={choose('mine')}>Delete it</button><button type='button' className='btn' onClick={choose('theirs')}>Keep it</button></>}
        {problem.is === 'clash' && what.is === 'edit' && <><button type='button' className='btn' onClick={choose('mine')}>Use mine</button><button type='button' className='btn' onClick={choose('theirs')}>Use theirs</button></>}
        {problem.is === 'gone' && <><button type='button' className='btn' onClick={choose('mine')}>Add it again</button><button type='button' className='btn' onClick={choose('drop')}>Leave it deleted</button></>}
        {problem.is === 'refused' && <><button type='button' className='btn' onClick={choose('mine')}>Try again</button><button type='button' className='btn' onClick={choose('drop')}>Discard</button></>}
      </div>
    </div>
  );
}
