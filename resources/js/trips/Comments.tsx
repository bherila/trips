import * as React from 'react';

import { send } from './api';
import { CheckField } from './form';
import type { Comment } from './types';

const when = new Intl.DateTimeFormat(undefined, { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });

interface CommentsProps { base: string; isOwner: boolean; emails: boolean; initial: Comment[] }

export function Comments({ base, isOwner, emails, initial }: CommentsProps) {
  const [comments, setComments] = React.useState(initial);
  const [body, setBody] = React.useState('');
  const [sending, setSending] = React.useState<string | null>(null);
  const [error, setError] = React.useState<string | null>(null);
  const [emailMe, setEmailMe] = React.useState(emails);
  const id = React.useId();

  const post = async (event: React.FormEvent) => {
    event.preventDefault();
    const text = body.trim();
    if (text === '' || sending !== null) return;
    // Show it at once; put the text back if the server refuses it.
    setSending(text);
    setBody('');
    setError(null);
    try {
      const saved = await send<Comment>('POST', `${base}/comments`, { body: text });
      setComments((now) => [...now, saved]);
    } catch (problem) {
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
      setComments((now) => now.filter((other) => other.id !== comment.id));
    } catch (problem) {
      setError(problem instanceof Error ? problem.message : 'The comment was not deleted. Try again.');
    }
  };

  const changeEmails = async (on: boolean) => {
    setEmailMe(on);
    setError(null);
    try {
      await send('PUT', `${base}/comment-emails`, { on });
    } catch (problem) {
      setEmailMe(!on);
      setError(problem instanceof Error ? problem.message : 'That was not saved. Try again.');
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
        {sending !== null && <li className='whitespace-pre-wrap break-words opacity-60'>{sending}</li>}
      </ul>
      <form className='mt-4' onSubmit={(event) => { void post(event); }}>
        <label htmlFor={id} className='sr-only'>Add a comment</label>
        <textarea id={id} rows={2} maxLength={4000} placeholder='Add a comment' className='w-full rounded-md border border-input bg-card px-3 py-2 text-base text-foreground sm:text-sm' value={body} onChange={(event) => setBody(event.target.value)} />
        {error && <div role='alert' className='text-sm text-destructive'>{error}</div>}
        <button type='submit' className='btn mt-2' disabled={sending !== null || body.trim() === ''}>Comment</button>
      </form>
      <div className='no-print mt-4 w-fit'>
        <CheckField label='Email me about new comments' checked={emailMe} onChange={(event) => { void changeEmails(event.target.checked); }} />
      </div>
    </>
  );
}
