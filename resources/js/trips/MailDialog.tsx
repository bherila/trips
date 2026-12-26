import * as React from 'react';

import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';

import { send } from './api';
import { TextField } from './form';
import type { MailProps } from './types';

interface MailDialogProps { base: string; mail: MailProps; onClose: () => void; onChanged: () => Promise<void> }

export function MailDialog({ base, mail, onClose, onChanged }: MailDialogProps) {
  const [copied, setCopied] = React.useState(false);
  const [busy, setBusy] = React.useState(false);
  const [error, setError] = React.useState<string | null>(null);

  const change = async (work: () => Promise<unknown>) => {
    setBusy(true);
    setError(null);
    try {
      await work();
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
          <DialogDescription>Forward a flight, hotel, car or ticket confirmation to this address. AI reads it and adds the plans, usually within a minute. You can undo it.</DialogDescription>
        </DialogHeader>
        <div className='flex items-end gap-2'>
          <TextField className='min-w-0 grow' label='This trip’s address' readOnly value={mail.address} onFocus={(event) => event.target.select()} />
          <button type='button' className='btn' onClick={() => { void navigator.clipboard.writeText(mail.address).then(() => setCopied(true)); }}>{copied ? 'Copied' : 'Copy'}</button>
        </div>
        <p className='text-sm'>Send from the email address you sign in with. Mail from anyone who cannot edit this trip waits here until one of you approves it. If the address gets around, <button type='button' className='underline' disabled={busy} onClick={() => { setCopied(false); void change(() => send('POST', `${base}/mail-address`)); }}>make a new one</button>; the old one stops working.</p>
        <p className='text-sm'>
          {mail.source === 'own' && 'Emails you forward are read with your own AI key.'}
          {mail.source === 'shared' && 'Emails you forward are read with this site’s AI key.'}
          {mail.source === 'limit' && <strong className='font-medium'>You have used today’s allowance of this site’s AI key. Try again tomorrow, or add your own key.</strong>}
          {mail.source === 'none' && <strong className='font-medium'>Emails you forward cannot be read until you add your AI key.</strong>}
          {' '}<a className='underline' href='/settings'>{mail.source === 'own' ? 'Change it in Settings' : mail.source === 'none' ? 'Add it in Settings' : 'Open Settings'}</a>
        </p>
        <p className='text-sm'>Trips keeps an encrypted diagnostic copy of forwarded mail for up to 12 months. You can clear your history in <a className='underline' href='/settings'>Settings</a>.</p>
        {error && <div role='alert' className='text-sm text-destructive'>{error}</div>}
      </DialogContent>
    </Dialog>
  );
}
