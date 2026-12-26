import * as React from 'react';
import { createPortal } from 'react-dom';

import { connection } from './connection';
import { documentName, documents, openDocument, removeDocument, storeDocument } from './documents';
import { generation, savedTrips } from './keep';
import { useStore } from './store';
import { download, downloading, sync, synced } from './sync';
import { whoIsThis } from './waiting';

export function OfflineTools() {
  const state = useStore(connection);
  const last = useStore(synced);
  const [busy, setBusy] = React.useState(false);
  const [slots, setSlots] = React.useState<HTMLElement[]>([]);
  React.useEffect(() => {
    const refresh = () => setSlots(Array.from(document.querySelectorAll<HTMLElement>('[data-save-trip]')));
    refresh();
    // The server-rendered list is replaced after edits.
    const observer = new MutationObserver(refresh);
    const parent = document.getElementById('live')?.parentElement;
    if (parent) observer.observe(parent, { childList: true });
    return () => observer.disconnect();
  }, []);
  if (slots.length === 0 && !document.getElementById('sync')) return null;

  return (
    <>
      <div className='mb-3 flex flex-wrap items-center gap-x-3 text-sm text-muted-foreground'>
        <span>{last ? `Last synced ${new Date(last).toLocaleString(undefined, { dateStyle: 'short', timeStyle: 'short' })}` : 'No recent sync'}</span>
        {state !== 'signed-out' && <button type='button' disabled={busy} className='plan-edit' onClick={() => {
          setBusy(true);
          void sync().finally(() => setBusy(false));
        }}>{busy ? 'Syncing…' : state === 'online' ? 'Sync now' : 'Retry connection'}</button>}
      </div>
      {slots.map((node) => createPortal(<TripCopy trip={node.dataset.saveTrip!} files={node.hasAttribute('data-files')} />, node, node.dataset.saveTrip))}
    </>
  );
}

function TripCopy({ trip, files }: { trip: string; files: boolean }) {
  const ready = useStore(savedTrips).has(trip);
  const active = useStore(downloading);
  const online = useStore(connection) === 'online';
  const [failed, setFailed] = React.useState(false);
  if (!('caches' in window) || !navigator.serviceWorker) return <p className='text-sm text-muted-foreground'>Offline storage unavailable</p>;

  return (
    <div className='my-2 flex flex-wrap items-baseline gap-x-3 gap-y-1 text-sm'>
      {ready ? <span className='font-medium text-emerald-700 dark:text-emerald-300'>✓ Available offline</span>
        : !online ? <span>Not saved offline</span>
          : <button className='plan-edit' type='button' disabled={active !== null} onClick={() => {
            setFailed(false);
            void download(trip).then(() => setFailed(!savedTrips.get().has(trip)), () => setFailed(true));
          }}>{active === trip ? 'Saving…' : 'Download for offline use'}</button>}
      {failed && !ready && <span role='alert'>Couldn’t save. Check your connection and free space, then retry.</span>}
      {files && <LocalFiles trip={trip} ready={ready} />}
    </div>
  );
}

function LocalFiles({ trip, ready }: { trip: string; ready: boolean }) {
  const [keys, setKeys] = React.useState<string[]>([]);
  const [error, setError] = React.useState('');
  const user = whoIsThis();
  React.useEffect(() => {
    let current = true;
    void documents(user, trip).then((entries) => {
      if (current) setKeys(entries);
    }, () => {
      if (current) setError('Device storage is unavailable.');
    });
    return () => { current = false; };
  }, [trip, user, ready]);

  async function save(file: File) {
    setError('');
    try {
      const before = await generation();
      const key = await storeDocument(user, trip, file);
      if (before !== await generation() || !savedTrips.get().has(trip)) return await removeDocument(key);
      setKeys((now) => [...now, key]);
    } catch (problem) {
      setError(problem instanceof DOMException ? 'Check device storage and try again.' : String(problem instanceof Error ? problem.message : problem));
    }
  }

  return (
    <details className='w-full max-w-sm'>
      <summary className='cursor-pointer font-medium'>Travel documents on this device ({keys.length})</summary>
      <p className='my-2 text-muted-foreground'>Save a boarding pass or reservation here. These private copies stay on this device and are deleted at sign-out. Keep the originals.</p>
      {keys.map((key) => (
        <div key={key} className='flex items-center justify-between gap-3'>
          <button type='button' className='plan-edit break-all text-left' onClick={() => { void openDocument(key).catch(() => setError('Could not open this copy.')); }}>{documentName(key)}</button>
          <button type='button' className='plan-edit' aria-label={`Remove ${documentName(key)}`} onClick={() => {
            if (window.confirm('Remove this copy from this device?')) void removeDocument(key).then(() => setKeys((now) => now.filter((entry) => entry !== key)), () => setError('Could not remove this copy.'));
          }}>Remove</button>
        </div>
      ))}
      {ready ? <label className='block py-2'>Add a PDF, PNG or JPEG up to 20 MB
        <input className='mt-1 block w-full file:mr-2 file:cursor-pointer file:rounded-md file:border file:p-2' type='file' accept='application/pdf,image/png,image/jpeg' onChange={(event) => {
          const file = event.target.files?.[0];
          if (file) void save(file);
          event.target.value = '';
        }} />
      </label> : <p>Save this trip offline first to add files.</p>}
      {error && <p role='alert'>{error}</p>}
    </details>
  );
}
