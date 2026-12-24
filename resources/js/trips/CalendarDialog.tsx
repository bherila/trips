import * as React from 'react';

import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';

import { send } from './api';
import { TextField } from './form';

interface CalendarDialogProps { base: string; onClose: () => void }

/** A private address with someone's own plans, for their calendar app (docs/CALENDAR.md). */
export function CalendarDialog({ base, onClose }: CalendarDialogProps) {
  /** Undefined until the server has said. */
  const [url, setUrl] = React.useState<string | null>();
  const [busy, setBusy] = React.useState(false);
  const [copied, setCopied] = React.useState(false);
  const [error, setError] = React.useState<string | null>(null);

  const ask = React.useCallback(async (method: 'GET' | 'POST' | 'DELETE') => {
    setBusy(true);
    setCopied(false);
    setError(null);
    try {
      setUrl((await send<{ url: string | null }>(method, `${base}/calendar`)).url);
    } catch (problem) {
      setError(problem instanceof Error ? problem.message : 'That did not work. Try again.');
    }
    setBusy(false);
  }, [base]);
  React.useEffect(() => { void ask('GET'); }, [ask]);

  const copy = async () => {
    setError(null);
    try {
      await navigator.clipboard.writeText(url ?? '');
      setCopied(true);
    } catch {
      setError('Could not copy the link. Select it and copy it yourself.');
    }
  };

  return (
    <Dialog open onOpenChange={(open) => { if (!open) onClose(); }}>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>Your plans in your calendar</DialogTitle>
          <DialogDescription>Subscribe once, and your calendar app keeps up with changes to your plans on this trip.</DialogDescription>
        </DialogHeader>
        {url === null && <div><button type='button' className='btn btn-primary' disabled={busy} onClick={() => { void ask('POST'); }}>Make a link</button></div>}
        {typeof url === 'string' && (
          <>
            <div><a className='btn btn-primary' href={url.replace(/^https?:/, 'webcal:')}>Open in your calendar app</a></div>
            <div className='flex items-end gap-2'>
              <TextField className='min-w-0 grow' label='Or add this address yourself' readOnly value={url} onFocus={(event) => event.target.select()} />
              <button type='button' className='btn' onClick={() => { void copy(); }}>{copied ? 'Copied' : 'Copy'}</button>
            </div>
            <p className='text-sm'>In Google Calendar on a computer, choose Other calendars, then From URL. Google can take a day to show changes.</p>
            <p className='text-sm'>Anyone with this address can see these plans, without confirmation numbers, prices or notes. If it gets around, <button type='button' className='underline' disabled={busy} onClick={() => { void ask('POST'); }}>make a new one</button> or <button type='button' className='underline' disabled={busy} onClick={() => { void ask('DELETE'); }}>turn it off</button>; the old one stops working.</p>
          </>
        )}
        {error && <div role='alert' className='text-sm text-destructive'>{error}</div>}
      </DialogContent>
    </Dialog>
  );
}
