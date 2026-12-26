import * as React from 'react';

import { ApiError, send } from './api';
import { CheckField } from './form';
import { latestComments } from './live';
import { connection } from './offline/connection';
import { postComment } from './offline/send';
import { useStore } from './offline/store';
import { sync } from './offline/sync';
import { drop, newId, onPosted, queue, waiting } from './offline/waiting';
import type { Comment } from './types';

const when = new Intl.DateTimeFormat(undefined, { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });

interface EmailChoiceProps { label: string; url: string; initial: boolean; onError: (message: string | null) => void }

/** Turns one kind of email about this trip on or off. */
function EmailChoice({ label, url, initial, onError }: EmailChoiceProps) {
  const [on, setOn] = React.useState(initial);
  // One at a time, so that the last answer saved is the one shown.
  const [saving, setSaving] = React.useState(false);

  const change = async (next: boolean) => {
    setOn(next);
    setSaving(true);
    onError(null);
    try {
      await send('PUT', url, { on: next });
    } catch (problem) {
      setOn(!next);
      onError(problem instanceof Error ? problem.message : 'That was not saved. Try again.');
    }
    setSaving(false);
  };

  return <CheckField label={label} checked={on} disabled={saving} onChange={(event) => { void change(event.target.checked); }} />;
}

interface CommentsProps { base: string; /** The trip's. */ title?: string; isOwner: boolean; emails: boolean; /** Null for someone who is not traveling. */ rideEmails?: boolean | null; initial: Comment[] }

export function Comments({ base, title = '', isOwner, emails, rideEmails = null, initial }: CommentsProps) {
  const [comments, setComments] = React.useState(initial);
  const [body, setBody] = React.useState('');
  const [sending, setSending] = React.useState<string | null>(null);
  const [error, setError] = React.useState<string | null>(null);
  const id = React.useId();
  const trip = base.split('/').pop() ?? '';
  const later = useStore(waiting).filter((change) => change.trip === trip && change.what.is === 'comment' && change.problem === null);

  /** What was posted and deleted here, and when: an answer asked for before that does not know. */
  const here = React.useRef(new Map<number, { at: number; comment: Comment | null }>());
  const note = React.useCallback((id: number, comment: Comment | null) => { here.current.set(id, { at: performance.now(), comment }); }, []);
  const add = React.useCallback((saved: Comment) => {
    note(saved.id, saved);
    setComments((now) => (now.some((one) => one.id === saved.id) ? now : [...now, saved]));
  }, [note]);
  const latest = useStore(latestComments);
  React.useEffect(() => {
    if (latest === null) return;
    const since = [...here.current].filter(([, { at }]) => at > latest.asked);
    const known = new Set(since.map(([key]) => key));
    setComments([...latest.comments.filter((one) => !known.has(one.id)), ...since.flatMap(([, { comment }]) => comment ?? [])].toSorted((a, b) => a.id - b.id));
  }, [latest]);
  React.useEffect(() => onPosted((where, comment) => { if (where === trip) add(comment); }), [trip, add]);

  const post = async (event: React.FormEvent) => {
    event.preventDefault();
    const text = body.trim();
    if (text === '' || sending !== null) return;
    // Show it at once; put the text back if the server refuses it.
    setBody('');
    setError(null);
    // Named here, so that one which arrived without an answer is not posted twice.
    const name = newId();
    const keep = (tried: boolean) => queue({ id: name, trip, tripTitle: title, names: {}, at: new Date().toISOString(), rev: 0, tried, problem: null, what: { is: 'comment', text } });
    if (connection.get() !== 'online') return keep(false);
    setSending(text);
    try {
      add(await postComment(base, text, name));
    } catch (problem) {
      if (problem instanceof ApiError && [0, 401, 419].includes(problem.status)) {
        keep(true);
        setSending(null);
        void sync();
        return;
      }
      // They may have started the next one: keep both.
      setBody((draft) => (draft.trim() === '' ? text : `${text}\n\n${draft}`));
      setError(problem instanceof Error ? problem.message : 'Your comment was not posted. Try again.');
    }
    setSending(null);
  };

  const remove = async (comment: Comment) => {
    setError(null);
    try {
      await send('DELETE', `/comments/${comment.id}`);
      note(comment.id, null);
      setComments((now) => now.filter((other) => other.id !== comment.id));
    } catch (problem) {
      setError(problem instanceof Error ? problem.message : 'The comment was not deleted. Try again.');
    }
  };

  return (
    <>
      <h2 className='text-lg font-medium'>Comments</h2>
      <ul className='mt-3 space-y-4'>
        {comments.map((comment) => (
          <li key={comment.id}>
            <span className='font-medium text-foreground'>{comment.author}</span>{' '}
            <time dateTime={comment.at} className='text-sm'>{when.format(new Date(comment.at))}</time>
            {(comment.mine || isOwner) && (
              <button type='button' className='plan-edit ml-3' onClick={() => { void remove(comment); }}>Delete<span className='sr-only'> comment by {comment.author}</span></button>
            )}
            <div className='whitespace-pre-wrap break-words text-foreground'>{comment.body}</div>
          </li>
        ))}
        {later.map(({ id: key, what, tried }) => what.is === 'comment' && (
          <li key={key} className='opacity-60'>
            <span className='text-sm'>Waiting to be sent</span>
            {!tried && <button type='button' className='plan-edit ml-3' onClick={() => drop(key)}>Delete<span className='sr-only'> your waiting comment</span></button>}
            <div className='whitespace-pre-wrap break-words'>{what.text}</div>
          </li>
        ))}
        {sending !== null && <li className='whitespace-pre-wrap break-words opacity-60'>{sending}</li>}
      </ul>
      <form className='mt-4' onSubmit={(event) => { void post(event); }}>
        <label htmlFor={id} className='sr-only'>Add a comment</label>
        <textarea id={id} rows={2} maxLength={4000} placeholder='Add a comment' className='w-full rounded-md border border-input bg-card px-3 py-2 text-base text-foreground sm:text-sm' value={body} onChange={(event) => setBody(event.target.value)} />
        {error && <div role='alert' className='text-sm text-destructive'>{error}</div>}
        <button type='submit' className='btn mt-2' disabled={sending !== null || body.trim() === ''}>Comment</button>
      </form>
      <div className='no-print mt-4 w-fit'>
        <EmailChoice label='Email me about new comments' url={`${base}/comment-emails`} initial={emails} onError={setError} />
        {rideEmails !== null && <EmailChoice label='Email me when my rides change' url={`${base}/ride-emails`} initial={rideEmails} onError={setError} />}
      </div>
    </>
  );
}
