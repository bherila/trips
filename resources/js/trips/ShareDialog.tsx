import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';

import { LinkField, useLink } from './link';

interface ShareDialogProps { base: string; title: string; onClose: () => void }

/** The trip's link for anyone to look at it, without signing in (docs/SHARING.md). */
export function ShareDialog({ base, title, onClose }: ShareDialogProps) {
  const { url, busy, error, ask } = useLink(`${base}/share`);
  // Phones have their own list of apps and people to send it to. Closing that is not a failure.
  const pass = (address: string) => { navigator.share({ title, url: address }).catch(() => {}); };

  return (
    <Dialog open onOpenChange={(open) => { if (!open) onClose(); }}>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>Share this trip</DialogTitle>
          <DialogDescription>Anyone with the link can look at the trip without signing in. They cannot change anything.</DialogDescription>
        </DialogHeader>
        <p className='text-sm'>They see who is going, the dates and all plans, also where you stay. They do not see confirmation numbers, prices, notes or comments.</p>
        {url === null && <div><button type='button' className='btn btn-primary' disabled={busy} onClick={() => { void ask('POST'); }}>Make a link</button></div>}
        {typeof url === 'string' && (
          <>
            {'share' in navigator && <div><button type='button' className='btn btn-primary' onClick={() => pass(url)}>Send the link</button></div>}
            <LinkField label='Link for anyone' url={url} />
            <p className='text-sm'>Everyone on the trip shares this one link. <button type='button' className='underline' disabled={busy} onClick={() => { void ask('DELETE'); }}>Turn it off</button> and it stops working for everybody who has it.</p>
          </>
        )}
        {error && <div role='alert' className='text-sm text-destructive'>{error}</div>}
      </DialogContent>
    </Dialog>
  );
}
