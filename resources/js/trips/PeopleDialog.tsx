import * as React from 'react';

import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';

import { send } from './api';
import { CheckField, SelectField, TextField } from './form';
import type { Person, TripLink } from './types';

/** What an invited person without an account is waiting for. */
function waiting(person: Person): string {
  if (person.invitation === 'failed') return 'The invitation could not be sent';
  if (person.invitation === 'sending') return 'Sending the invitation';

  return 'Has not signed in yet';
}

const day = (date: string) => new Date(`${date}T12:00`).toLocaleDateString(undefined, { month: 'short', day: 'numeric' });

function about(person: Person): string {
  const { starts_on: from, ends_on: to } = person;

  return [
    person.traveler_id === null ? 'Not traveling' : null,
    from && to ? `${day(from)} to ${day(to)}` : from ? `From ${day(from)}` : to ? `Until ${day(to)}` : null,
    person.member_id === null ? 'Cannot open this trip' : person.email,
    person.pending ? waiting(person) : null,
  ].filter(Boolean).join(' · ');
}

/** The form under the list: someone new, a traveler to change, or a traveler to invite. */
interface Form { is: 'add' | 'edit' | 'invite'; person: Person | null }

interface PersonFormProps { base: string; form: Form; isOwner: boolean; suggestions: { name: string; email: string }[]; busy: boolean; onSubmit: (work: () => Promise<void>, done: string) => void; onCancel: () => void }

function PersonForm({ base, form: { is, person }, isOwner, suggestions, busy, onSubmit, onCancel }: PersonFormProps) {
  const [name, setName] = React.useState(person?.name ?? '');
  const [email, setEmail] = React.useState('');
  const [going, setGoing] = React.useState(true);
  const [chosenRole, setRole] = React.useState<'viewer' | 'editor' | null>(null);
  const [from, setFrom] = React.useState(person?.starts_on ?? '');
  const [to, setTo] = React.useState(person?.ends_on ?? '');
  // Travelers add their own flights, so they can edit unless the owner says otherwise.
  const role = chosenRole ?? (going ? 'editor' : 'viewer');
  const [byLink, setByLink] = React.useState(false);
  const link = isOwner && is !== 'edit' && byLink;
  const invites = !link && isOwner && is !== 'edit' && (is === 'invite' || email !== '' || !going);

  const save = async () => {
    if (is === 'edit') await send('PUT', `/travelers/${person?.traveler_id}`, { name, starts_on: from || null, ends_on: to || null });
    else if (link) await send('POST', `${base}/links`, { role, traveler_id: person?.traveler_id ?? null, traveler_name: person === null && going ? name : null });
    else if (invites) await send('POST', `${base}/members`, { email, role, traveler_id: person?.traveler_id ?? null, traveler_name: person === null && going ? name : null });
    else await send('POST', `${base}/travelers`, { name });
  };

  return (
    <form className='space-y-3' onSubmit={(event) => { event.preventDefault(); onSubmit(save, link ? 'The link is ready. Copy it below and send it yourself.' : invites ? `${email} was invited.` : is === 'edit' ? 'Saved.' : `${name} was added.`); }}>
      <h3 className='font-medium'>{is === 'add' ? 'Add someone' : is === 'edit' ? `Change ${person?.name}` : `Invite ${person?.name}`}</h3>
      {is !== 'invite' && going && <TextField label='Name' required maxLength={80} autoComplete='off' value={name} onChange={(event) => setName(event.target.value)} />}
      {is === 'edit' && (
        <div className='grid grid-cols-2 gap-3'>
          <TextField label='First day' type='date' value={from} onChange={(event) => setFrom(event.target.value)} />
          <TextField label='Last day' type='date' min={from} value={to} onChange={(event) => setTo(event.target.value)} />
          <div className='col-span-2 text-sm text-muted-foreground'>Only needed if they are not there for the whole trip. Flights are used when there are any.</div>
        </div>
      )}
      {isOwner && is !== 'edit' && !byLink && (
        <>
          <TextField label='Email address' type='email' required={is === 'invite' || !going} maxLength={254} list='people-you-know' autoComplete='off' hint={is === 'add' && going ? 'They get an invitation to open this trip. Leave it empty for a child, or to invite them later.' : undefined} value={email} onChange={(event) => setEmail(event.target.value)} />
          <datalist id='people-you-know'>{suggestions.map((known) => <option key={known.email} value={known.email}>{known.name}</option>)}</datalist>
        </>
      )}
      {isOwner && is === 'add' && <CheckField label='They are traveling' checked={going} onChange={(event) => setGoing(event.target.checked)} />}
      {isOwner && is !== 'edit' && <CheckField label='Give me a link to send instead of an email' checked={byLink} onChange={(event) => setByLink(event.target.checked)} />}
      {link && <div className='text-sm text-muted-foreground'>Whoever uses the link first joins this trip, and it shows them your name.</div>}
      {(invites || link) && (
        <SelectField label='They can' value={role} onChange={(event) => setRole(event.target.value === 'editor' ? 'editor' : 'viewer')}>
          <option value='editor'>View, comment and edit</option>
          <option value='viewer'>View and comment</option>
        </SelectField>
      )}
      <div className='flex gap-2'>
        <button type='submit' className='btn btn-primary' disabled={busy}>{is === 'edit' ? 'Save' : link ? 'Make a link' : invites ? 'Send invitation' : 'Add'}</button>
        {is !== 'add' && <button type='button' className='btn' onClick={onCancel}>Cancel</button>}
      </div>
    </form>
  );
}

interface LinkRowProps { link: TripLink; busy: boolean; onCopy: (url: string) => void; onCancel: () => void }

function LinkRow({ link, busy, onCopy, onCancel }: LinkRowProps) {
  const label = `Link${link.name ? ` for ${link.name}` : ''}`;

  return (
    <li className='space-y-2 py-2'>
      <div>
        <div className='font-medium text-foreground'>{label}</div>
        <div className='text-sm'>{link.used ? 'Used, but they have not opened Trips yet' : `Works for one person until ${new Date(link.expires_at).toLocaleDateString(undefined, { month: 'short', day: 'numeric' })} · ${link.role === 'editor' ? 'Can edit' : 'Can view'}`}</div>
      </div>
      {link.url !== null && (
        <div className='flex gap-2'>
          <input readOnly aria-label={label} className='min-h-9 w-full min-w-0 rounded-md border border-input bg-card px-3 text-sm' value={link.url} onFocus={(event) => event.target.select()} />
          <button type='button' className='btn' onClick={() => onCopy(link.url ?? '')}>Copy<span className='sr-only'> {label}</span></button>
          <button type='button' className='btn' disabled={busy} onClick={onCancel}>Cancel<span className='sr-only'> {label}</span></button>
        </div>
      )}
    </li>
  );
}

interface PeopleDialogProps { base: string; isOwner: boolean; canEdit: boolean; onClose: () => void; onChanged: () => void }

/** Everyone on the trip in one list: who is going, and who can open it here. */
export function PeopleDialog({ base, isOwner, canEdit, onClose, onChanged }: PeopleDialogProps) {
  const [people, setPeople] = React.useState<Person[] | null>(null);
  const [suggestions, setSuggestions] = React.useState<{ name: string; email: string }[]>([]);
  const [links, setLinks] = React.useState<TripLink[]>([]);
  /** Whether the trip has a link for anyone to look at it (ShareDialog). */
  const [shared, setShared] = React.useState(false);
  const [form, setForm] = React.useState<Form>({ is: 'add', person: null });
  const [formKey, setFormKey] = React.useState(0);
  const [removing, setRemoving] = React.useState<Person | null>(null);
  const [busy, setBusy] = React.useState(false);
  const [error, setError] = React.useState<string | null>(null);
  const [done, setDone] = React.useState<string | null>(null);

  const load = React.useCallback(async () => {
    const answer = await send<{ people: Person[]; suggestions: { name: string; email: string }[]; links: TripLink[]; shared?: boolean }>('GET', `${base}/members`);
    setPeople(answer.people);
    setSuggestions(answer.suggestions);
    setLinks(answer.links);
    setShared(answer.shared ?? false);
  }, [base]);

  const attempt = React.useCallback(async (work: () => Promise<void>, message: string | null = null) => {
    setBusy(true);
    setError(null);
    setDone(null);
    try {
      await work();
      setDone(message);
    } catch (problem) {
      setError(problem instanceof Error ? problem.message : 'That did not work. Try again.');
    }
    setBusy(false);
  }, []);

  React.useEffect(() => { void attempt(load); }, [attempt, load]);

  const show = (next: Form) => {
    setRemoving(null);
    setForm(next);
    setFormKey((key) => key + 1);
  };
  /** Saves, then shows the list and the page as the server now has them. */
  const change = (work: () => Promise<unknown>, message: string | null = null) => attempt(async () => {
    await work();
    show({ is: 'add', person: null });
    await load();
    onChanged();
  }, message);

  const copy = (url: string) => attempt(async () => {
    try {
      await navigator.clipboard.writeText(url);
    } catch {
      throw new Error('Could not copy the link. Select it and copy it yourself.');
    }
  }, 'Copied.');

  const remove = (person: Person) => change(async () => {
    await send('DELETE', person.member_id !== null && person.role !== 'owner' ? `/members/${person.member_id}` : `/travelers/${person.traveler_id}`);
    if (person.me && person.role !== 'owner') window.location.assign('/trips');
  });

  return (
    <Dialog open onOpenChange={(open) => { if (!open) onClose(); }}>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>People</DialogTitle>
          {isOwner && <DialogDescription>People who can edit see everything. People who can only view see confirmation numbers and prices if you turn that on under Edit trip.</DialogDescription>}
        </DialogHeader>
        <ul className='divide-y divide-border'>
          {people?.map((person) => (
            <li key={person.traveler_id ?? person.member_id} className='py-2'>
              <div className='flex flex-wrap items-center justify-between gap-2'>
                <div className='min-w-0'>
                  <div className='truncate font-medium text-foreground'>{person.name}{person.me && ' (you)'}</div>
                  <div className='text-sm break-words'>{about(person)}</div>
                </div>
                {person.role === 'owner' && <span className='text-sm'>Owner</span>}
                {person.role !== null && person.role !== 'owner' && (isOwner ? (
                  <select aria-label={`What ${person.name} can do`} className='min-h-9 rounded-md border border-input bg-card px-2 text-sm' value={person.role} disabled={busy} onChange={(event) => { const role = event.target.value; void change(() => send('PUT', `/members/${person.member_id}`, { role })); }}>
                    <option value='viewer'>Can view</option>
                    <option value='editor'>Can edit</option>
                  </select>
                ) : <span className='text-sm'>{person.role === 'editor' ? 'Can edit' : 'Can view'}</span>)}
              </div>
              <div className='flex flex-wrap gap-x-4'>
                {canEdit && person.traveler_id !== null && <button type='button' className='plan-edit' onClick={() => show({ is: 'edit', person })}>Change<span className='sr-only'> {person.name}</span></button>}
                {canEdit && person.traveler_id === null && <button type='button' className='plan-edit' disabled={busy} onClick={() => { void change(() => send('POST', `${base}/travelers`, { name: person.name.slice(0, 80), membership_id: person.member_id })); }}>Add as a traveler<span className='sr-only'>: {person.name}</span></button>}
                {isOwner && person.member_id === null && <button type='button' className='plan-edit' onClick={() => show({ is: 'invite', person })}>Invite<span className='sr-only'> {person.name}</span></button>}
                {isOwner && person.pending && <button type='button' className='plan-edit' disabled={busy} onClick={() => { void change(() => send('POST', `/members/${person.member_id}/send-again`)); }}>Send again<span className='sr-only'> to {person.name}</span></button>}
                {person.role === 'owner' ? canEdit && person.traveler_id !== null && <button type='button' className='plan-edit' onClick={() => setRemoving(person)}>Not traveling</button>
                  : (isOwner || person.me || (canEdit && person.member_id === null)) && <button type='button' className='plan-edit' onClick={() => setRemoving(person)}>{person.me ? 'Leave' : 'Remove'}<span className='sr-only'> {person.me ? 'this trip' : person.name}</span></button>}
              </div>
              {removing === person && (
                <div className='gap-note'>
                  <div className='text-sm'>{[person.traveler_id !== null && `Plans only for ${person.me ? 'you' : person.name} are deleted.`, person.member_id !== null && person.role !== 'owner' && `${person.me ? 'You' : 'They'} can no longer open this trip${shared ? ', except with its share link, which works until someone turns it off' : ''}.`].filter(Boolean).join(' ')}</div>
                  <div className='flex gap-2'>
                    <button type='button' className='btn' onClick={() => setRemoving(null)}>Keep</button>
                    <button type='button' className='btn btn-primary' disabled={busy} onClick={() => { void remove(person); }}>{person.role === 'owner' ? 'Not traveling' : person.me ? 'Leave' : 'Remove'}</button>
                  </div>
                </div>
              )}
            </li>
          ))}
        </ul>
        {links.length > 0 && (
          <ul className='divide-y divide-border border-t border-border' aria-label='Links you made'>
            {links.map((link) => <LinkRow key={link.id} link={link} busy={busy} onCopy={(url) => { void copy(url); }} onCancel={() => { void change(() => send('DELETE', `/trip-links/${link.id}`), 'The link no longer works.'); }} />)}
          </ul>
        )}
        <div role='status' className='text-sm text-muted-foreground'>{done}</div>
        {error && <div role='alert' className='text-sm text-destructive'>{error}</div>}
        {canEdit && people !== null && <PersonForm key={formKey} base={base} form={form} isOwner={isOwner} suggestions={suggestions} busy={busy} onSubmit={(work, message) => { void change(work, message); }} onCancel={() => show({ is: 'add', person: null })} />}
      </DialogContent>
    </Dialog>
  );
}
