import * as React from 'react';

import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';

import { send } from './api';
import { SelectField, TextField } from './form';
import type { MailProps } from './types';

const PROVIDERS = { anthropic: 'Claude (Anthropic)', gemini: 'Gemini (Google)', meta: 'Muse (Meta)' } as const;

interface MailDialogProps { base: string; mail: MailProps; isOwner: boolean; onClose: () => void; onChanged: () => Promise<void> }

export function MailDialog({ base, mail, isOwner, onClose, onChanged }: MailDialogProps) {
  const [copied, setCopied] = React.useState(false);
  const [provider, setProvider] = React.useState('anthropic');
  const [key, setKey] = React.useState('');
  const [busy, setBusy] = React.useState(false);
  const [error, setError] = React.useState<string | null>(null);

  const change = async (work: () => Promise<unknown>) => {
    setBusy(true);
    setError(null);
    try {
      await work();
      setKey('');
      await onChanged();
    } catch (problem) {
      setError(problem instanceof Error ? problem.message : 'That did not work. Try again.');
    }
    setBusy(false);
  };

  return (
    <Dialog open onOpenChange={(open) => { if (!open) onClose(); }}>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>Forward emails</DialogTitle>
          <DialogDescription>Forward a flight, hotel, car or ticket confirmation to this address. AI reads it and adds the plans, usually within a few minutes. You can undo it.</DialogDescription>
        </DialogHeader>
        <div className='flex items-end gap-2'>
          <TextField className='min-w-0 grow' label='This trip’s address' readOnly value={mail.address} onFocus={(event) => event.target.select()} />
          <button type='button' className='btn' onClick={() => { void navigator.clipboard.writeText(mail.address).then(() => setCopied(true)); }}>{copied ? 'Copied' : 'Copy'}</button>
        </div>
        <p className='text-sm'>Send from the email address you sign in with. Mail from anyone who cannot edit this trip waits here until one of you approves it. If the address gets around, <button type='button' className='underline' disabled={busy} onClick={() => { setCopied(false); void change(() => send('POST', `${base}/mail-address`)); }}>make a new one</button>; the old one stops working.</p>
        {mail.source === null && !isOwner && <p className='text-sm font-medium'>Emails cannot be read yet: the trip’s owner needs to add an AI key here.</p>}
        {isOwner && mail.source === 'own' && (
          <div className='flex flex-wrap items-center justify-between gap-2 text-sm'>
            <span>Read with your own {PROVIDERS[mail.provider as keyof typeof PROVIDERS] ?? 'AI'} key.</span>
            <button type='button' className='btn' disabled={busy} onClick={() => { void change(() => send('DELETE', '/ai-key')); }}>Remove key</button>
          </div>
        )}
        {isOwner && mail.source !== 'own' && (
          <form className='space-y-3' onSubmit={(event) => { event.preventDefault(); void change(() => send('PUT', '/ai-key', { provider, key })); }}>
            <p className='text-sm font-medium'>{mail.source === null ? 'Add an AI key so emails can be read.' : 'Emails are read with this site’s AI key. You can use your own instead.'}</p>
            <SelectField label='AI service' value={provider} onChange={(event) => setProvider(event.target.value)}>
              {Object.entries(PROVIDERS).map(([id, name]) => <option key={id} value={id}>{name}</option>)}
            </SelectField>
            <TextField label='API key' type='password' required maxLength={400} autoComplete='off' value={key} onChange={(event) => setKey(event.target.value)} hint='Used only for emails sent to trips you own. It is stored encrypted and never shown again.' />
            <button type='submit' className='btn btn-primary' disabled={busy}>Save key</button>
          </form>
        )}
        {error && <div role='alert' className='text-sm text-destructive'>{error}</div>}
      </DialogContent>
    </Dialog>
  );
}
