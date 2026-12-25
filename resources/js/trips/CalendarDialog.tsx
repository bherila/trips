import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';

import { LinkField, useLink } from './link';

interface CalendarDialogProps { base: string; onClose: () => void }

/** A private address with someone's own plans, for their calendar app (docs/CALENDAR.md). */
export function CalendarDialog({ base, onClose }: CalendarDialogProps) {
  const { url, busy, error, ask } = useLink(`${base}/calendar`);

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
            <LinkField label='Or add this address yourself' url={url} />
            <p className='text-sm'>In Google Calendar on a computer, choose Other calendars, then From URL. Google can take a day to show changes.</p>
            <p className='text-sm'>Anyone with this address can see these plans, without confirmation numbers, prices or notes. If it gets around, <button type='button' className='underline' disabled={busy} onClick={() => { void ask('POST'); }}>make a new one</button> or <button type='button' className='underline' disabled={busy} onClick={() => { void ask('DELETE'); }}>turn it off</button>; the old one stops working.</p>
          </>
        )}
        {error && <div role='alert' className='text-sm text-destructive'>{error}</div>}
      </DialogContent>
    </Dialog>
  );
}
