import * as React from 'react';

import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';

import { send } from './api';
import { SelectField, TextField } from './form';
import type { Member } from './types';

/** What an invited person without an account is waiting for. */
function waiting(member: Member): string {
  if (member.invitation === 'failed') return 'The invitation could not be sent';
  if (member.invitation === 'sending') return 'Sending the invitation';

  return 'Has not signed in yet';
}

interface Props { base: string; isOwner: boolean; merged: boolean; onClose: () => void; onChanged: () => void }

export function PeopleDialog({ base, isOwner, merged, onClose, onChanged }: Props) {
  const [members, setMembers] = React.useState<Member[] | null>(null);
  const [suggestions, setSuggestions] = React.useState<{ name: string; email: string }[]>([]);
  const [email, setEmail] = React.useState('');
  const [role, setRole] = React.useState<'viewer' | 'editor'>('viewer');
  const [busy, setBusy] = React.useState(false);
  const [error, setError] = React.useState<string | null>(null);
  const [sent, setSent] = React.useState<string | null>(null);

  const attempt = React.useCallback(async (work: () => Promise<void>) => {
    setBusy(true);
    setError(null);
    setSent(null);
    try {
      await work();
    } catch (problem) {
      setError(problem instanceof Error ? problem.message : 'That did not work. Try again.');
    }
    setBusy(false);
  }, []);

  React.useEffect(() => {
    void attempt(async () => {
      const answer = await send<{ members: Member[]; suggestions: { name: string; email: string }[] }>('GET', `${base}/members`);
      setMembers(answer.members);
      setSuggestions(answer.suggestions);
    });
  }, [attempt, base]);

  const invite = (event: React.FormEvent) => {
    event.preventDefault();
    void attempt(async () => {
      const added = await send<Member>('POST', `${base}/members`, { email, role });
      setMembers((now) => [...(now ?? []), added]);
      setSent(email);
      setEmail('');
    });
  };

  const change = (member: Member, next: string) => attempt(async () => {
    const saved = await send<Member>('PUT', `/members/${member.id}`, { role: next });
    setMembers((now) => now?.map((other) => (other.id === saved.id ? saved : other)) ?? null);
  });

  const sendAgain = (member: Member) => attempt(async () => {
    const saved = await send<Member>('POST', `/members/${member.id}/send-again`);
    setMembers((now) => now?.map((other) => (other.id === saved.id ? saved : other)) ?? null);
  });

  const remove = (member: Member) => attempt(async () => {
    await send('DELETE', `/members/${member.id}`);
    if (member.me) {
      window.location.assign('/trips');
      return;
    }
    setMembers((now) => now?.filter((other) => other.id !== member.id) ?? null);
    onChanged();
  });

  return (
    <Dialog open onOpenChange={(open) => { if (!open) onClose(); }}>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>{isOwner ? 'Share' : 'People'}</DialogTitle>
          {isOwner && <DialogDescription>{merged ? 'People here see every trip in it and can add their own.' : 'People who can view see times and places. They see confirmation numbers and prices only if you turn that on under Edit trip.'}</DialogDescription>}
        </DialogHeader>
        {isOwner && (
          <form onSubmit={invite} className='space-y-3'>
            <TextField label='Email address' type='email' required maxLength={254} list='people-you-know' autoComplete='off' value={email} onChange={(event) => setEmail(event.target.value)} />
            <datalist id='people-you-know'>{suggestions.map((person) => <option key={person.email} value={person.email}>{person.name}</option>)}</datalist>
            <SelectField label='They can' value={role} onChange={(event) => setRole(event.target.value === 'editor' ? 'editor' : 'viewer')}>
              <option value='viewer'>View and comment</option>
              <option value='editor'>View, comment and edit</option>
            </SelectField>
            <button type='submit' className='btn btn-primary' disabled={busy}>Send invitation</button>
          </form>
        )}
        <div role='status' className='text-sm text-muted-foreground'>{sent !== null && `${sent} was invited.`}</div>
        {error && <div role='alert' className='text-sm text-destructive'>{error}</div>}
        <ul className='divide-y divide-border'>
          {members?.map((member) => (
            <li key={member.id} className='flex flex-wrap items-center justify-between gap-2 py-2'>
              <div className='min-w-0'>
                <div className='truncate font-medium text-foreground'>{member.name}{member.me && ' (you)'}</div>
                <div className='truncate text-sm'>{[member.email, member.pending ? waiting(member) : null].filter(Boolean).join(' · ')}</div>
              </div>
              {member.role === 'owner' ? <span className='text-sm'>Owner</span> : (
                <div className='flex items-center gap-2'>
                  {isOwner ? (
                    <select aria-label={`What ${member.name} can do`} className='min-h-9 rounded-md border border-input bg-card px-2 text-sm' value={member.role} disabled={busy} onChange={(event) => { void change(member, event.target.value); }}>
                      <option value='viewer'>Can view</option>
                      <option value='editor'>Can edit</option>
                    </select>
                  ) : <span className='text-sm'>{member.role === 'editor' ? 'Can edit' : 'Can view'}</span>}
                  {isOwner && member.pending && <button type='button' className='btn' disabled={busy} onClick={() => { void sendAgain(member); }}>Send again</button>}
                  {(isOwner || member.me) && <button type='button' className='btn' disabled={busy} onClick={() => { void remove(member); }}>{member.me ? 'Leave' : 'Remove'}</button>}
                </div>
              )}
            </li>
          ))}
        </ul>
      </DialogContent>
    </Dialog>
  );
}
