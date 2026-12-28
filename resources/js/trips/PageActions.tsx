import * as React from 'react';
import { createPortal } from 'react-dom';

import { AiKeyDialog } from './AiKeyDialog';
import { send } from './api';
import { CalendarDialog } from './CalendarDialog';
import { FormDialog } from './form';
import { Itinerary } from './Itinerary';
import { refreshLive } from './live';
import { MailDialog } from './MailDialog';
import { NotDecided } from './NotDecided';
import { tidy } from './offline/changes';
import { connection } from './offline/connection';
import { preview } from './offline/preview';
import { save } from './offline/send';
import { useStore } from './offline/store';
import { arrivals, sync } from './offline/sync';
import { newId, waiting, type What } from './offline/waiting';
import { type OpenDraft, OpenItemDialog } from './OpenItemDialog';
import { PartDialog } from './PartDialog';
import { partOf } from './parts';
import { PeopleDialog } from './PeopleDialog';
import { PlanDialog } from './PlanDialog';
import type { Draft } from './quick';
import { RideDialog } from './RideDialog';
import { SharedAiKeyDialog } from './SharedAiKeyDialog';
import { ShareDialog } from './ShareDialog';
import { TripDialog } from './TripDialog';
import { PartFoot, PartHead, Parts } from './TripParts';
import type { ItineraryData, OpenItem, PageProps, Plan, Ride, TripPart } from './types';

type Open =
  | { is: 'new-trip' | 'edit-trip' | 'people' | 'calendar' | 'share' | 'mail' | 'ai-key' | 'shared-ai-key' }
  | { is: 'plan'; plan: Plan | null; draft?: Draft; version: string | null; date: string; part?: TripPart | null; decides?: OpenItem | null }
  | { is: 'open-item'; item: OpenItem | null; draft: OpenDraft | null }
  | { is: 'part'; part: TripPart | null }
  | { is: 'ride'; ride: Ride; plan: Plan | null; version: string | null }
  | { is: 'delete-plan'; plan: Plan; version: string | null }
  | { is: 'confirm'; title: string; description: string; submit: string; url: string; leave: boolean };

const NONE: string[] = [];
const NO_PARTS: TripPart[] = [];
const NOTHING_OPEN: OpenItem[] = [];

const SIMPLE = ['new-trip', 'edit-trip', 'people', 'calendar', 'share', 'mail', 'ai-key', 'shared-ai-key'] as const;

/** Without a connection, one traveler's plans come from the saved page of the whole trip, so the address decides. */
function onlyFor(data: ItineraryData): ItineraryData {
  const asked = new URLSearchParams(window.location.search).get('traveler');

  return data.only === null && data.lanes.some(({ id }) => id === asked) ? { ...data, only: asked } : data;
}

const askedPart = () => new URLSearchParams(window.location.search).get('part');

interface PageActionsProps { initial: PageProps }

/** The dialogs of a page, and a trip's days. Buttons, also those in the server's HTML, carry `data-action`. */
export function PageActions({ initial }: PageActionsProps) {
  const [props, setProps] = React.useState(initial);
  const [open, setOpen] = React.useState<Open | null>(null);
  const [notice, setNotice] = React.useState<string | null>(null);
  const close = () => setOpen(null);
  const base = 'base' in props ? props.base : '';

  const refresh = React.useCallback(async () => {
    try {
      const next = await refreshLive();
      if (next !== null) setProps(JSON.parse(next) as PageProps);
    } catch {
      // The connection went away. This page stays as it is until it is back.
      connection.set('offline');
    }
  }, []);
  const parts = props.page === 'trip' ? props.itinerary.parts ?? NO_PARTS : NO_PARTS;
  const openItems = props.page === 'trip' ? props.itinerary.open_items ?? NOTHING_OPEN : NOTHING_OPEN;
  const [partId, setPartId] = React.useState(askedPart);
  React.useEffect(() => {
    const go = () => setPartId(askedPart());
    // Every part is already here, so its links change what is shown without a new page.
    const click = (event: MouseEvent) => {
      const link = (event.target as Element | null)?.closest?.('a[data-part]');
      if (!(link instanceof HTMLAnchorElement) || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
      event.preventDefault();
      window.history.pushState(null, '', link.href);
      go();
      window.scrollTo(0, 0);
    };
    document.addEventListener('click', click);
    window.addEventListener('popstate', go);

    return () => {
      document.removeEventListener('click', click);
      window.removeEventListener('popstate', go);
    };
  }, []);
  const saved = async () => {
    await refresh();
    close();
  };

  // What waited has arrived, or this page was a saved copy: show what the server says now.
  const arrived = useStore(arrivals);
  React.useEffect(() => { if (arrived > 0) void refresh(); }, [arrived, refresh]);
  const changes = useStore(waiting);
  const trip = props.page === 'trip' ? props : null;
  const shown = React.useMemo(() => {
    if (trip === null) return null;
    const saved = onlyFor(trip.itinerary);
    // What waits on this device belongs to someone on the trip, not to whoever looks at it by its link.
    const data = trip.shared ? saved : preview(saved, trip.id, changes);

    return { ...data, part: data.only === null ? data.parts?.find(({ id }) => id === partId) ?? null : null };
  }, [trip, changes, partId]);
  const online = useStore(connection) === 'online';
  React.useEffect(() => { if (online) setNotice(null); }, [online]);

  React.useEffect(() => {
    const act = async (button: HTMLButtonElement) => {
      const { action = '', plan, draft, ride, date = '', method, url = '', version: seen } = button.dataset;
      const version = seen || null;
      const simple = SIMPLE.find((known) => known === action);
      setNotice(null);
      const offline = connection.get() !== 'online';
      // A ride is also a plan, and those can be changed without a connection.
      if (action === 'add-plan') setOpen({ is: 'plan', plan: null, version: null, date, part: parts.find((one) => one.id === button.dataset.part) ?? null });
      else if (action === 'decide') {
        // As its card shows it: a plan that waits here may have settled it for some people.
        const decides = (shown?.open_items ?? NOTHING_OPEN).find((one) => one.id === button.dataset.id) ?? null;
        setOpen({ is: 'plan', plan: null, version: null, date, part: parts.find((one) => one.id === decides?.part_id) ?? null, decides });
      } else if (action === 'add-like' && draft) setOpen({ is: 'plan', plan: null, draft: JSON.parse(draft) as Draft, version: null, date });
      else if (plan && (action === 'edit-plan' || (offline && action === 'ride'))) setOpen({ is: 'plan', plan: JSON.parse(plan) as Plan, version, date });
      else if (offline && action !== '') setNotice('That needs a connection. You can still add and change plans, and comment.');
      else if (action === 'add-part') setOpen({ is: 'part', part: null });
      else if (action === 'edit-part') setOpen({ is: 'part', part: parts.find((one) => one.id === button.dataset.id) ?? null });
      else if (action === 'edit-open') setOpen({ is: 'open-item', item: openItems.find((one) => one.id === button.dataset.id) ?? null, draft: null });
      else if (simple) setOpen({ is: simple });
      else if (action === 'ride' && ride) setOpen({ is: 'ride', ride: JSON.parse(ride) as Ride, plan: plan ? JSON.parse(plan) as Plan : null, version });
      else if (action === 'remove-ai-key') {
        setOpen({ is: 'confirm', title: 'Remove your AI key?', description: 'It is deleted from this site. You can add it again.', submit: 'Remove', url: '/ai-key', leave: false });
      } else if (action === 'remove-shared-ai-key') {
        setOpen({ is: 'confirm', title: 'Remove the AI key for everyone?', description: 'People without their own key can no longer have emails read.', submit: 'Remove', url: '/shared-ai-key', leave: false });
      } else if (action === 'forget-shared') {
        setOpen({ is: 'confirm', title: `Remove ${button.dataset.title} from your list?`, description: 'The trip and its link stay as they are. Opening the link again puts it back here.', submit: 'Remove', url, leave: false });
      } else if (action === 'clear-history') {
        setOpen({ is: 'confirm', title: 'Delete your diagnostic history?', description: 'This permanently removes your saved request and email history across all trips. New activity will start a new history.', submit: 'Delete history', url: '/request-history', leave: false });
      } else if (action === 'disconnect-apps') {
        setOpen({ is: 'confirm', title: 'Disconnect every AI app?', description: 'They can no longer see or change your trips. You can connect them again.', submit: 'Disconnect', url: '/connected-apps', leave: false });
      } else if (action === 'email') {
        const label = button.textContent;
        button.disabled = true;
        if (url.endsWith('/read')) button.textContent = 'Reading…';
        try {
          await send(method === 'DELETE' ? 'DELETE' : 'POST', url);
          await refresh();
        } catch (problem) {
          button.disabled = false;
          button.textContent = label;
          setNotice(problem instanceof Error ? problem.message : 'That did not work. Try again.');
        }
      }
    };
    const click = (event: MouseEvent) => {
      const button = (event.target as Element | null)?.closest?.('button[data-action]');
      if (button instanceof HTMLButtonElement) void act(button);
    };
    document.addEventListener('click', click);

    return () => document.removeEventListener('click', click);
  }, [refresh, parts, openItems, shown]);

  // An email being read finishes on its own, so look again while one is.
  React.useEffect(() => {
    const timer = setInterval(() => {
      if (!document.hidden && document.querySelector('#live [data-email="reading"]')) void refresh();
    }, 10_000);

    return () => clearInterval(timer);
  }, [refresh]);

  /** Saves a change to a plan, or keeps it on this device. Throws what the server says is wrong with it. */
  const change = async (id: string, what: What) => {
    if (trip === null) return;
    const names = Object.fromEntries([...trip.travelers, ...parts].map(({ id: key, name }) => [key, name]));
    if (await save({ id, trip: trip.id, tripTitle: trip.title, names, at: new Date().toISOString(), rev: 0, tried: false, problem: null, what })) return saved();
    close();
    void sync();
    if (waiting.get().some((one) => one.id === id && one.problem !== null)) document.getElementById('sync')?.scrollIntoView();
  };
  const part = shown?.part ?? null;
  const partEmpty = shown !== null && part !== null && !shown.items.some(({ plan }) => partOf(plan, parts, shown.lanes.map(({ id }) => id))?.id === part.id);
  const plans = React.useMemo(() => shown?.items.map((item) => item.plan) ?? [], [shown]);
  const days = document.getElementById('itinerary');

  return (
    <>
      {shown && days && createPortal(
        <>
          {/* The server says this when it made the page for one traveler. */}
          {shown.only !== trip?.itinerary.only && <p className='mt-4'>Only {shown.lanes.find(({ id }) => id === shown.only)?.name}'s plans. <a href={base} className='no-print'>Show everyone's</a></p>}
          {part !== null && <PartHead part={part} data={shown} base={base} canEdit={trip?.canEdit ?? false} />}
          {part === null && shown.only === null && parts.length > 0 && <Parts data={shown} base={base} canEdit={trip?.canEdit ?? false} />}
          <NotDecided data={shown} canEdit={trip?.canEdit ?? false} />
          {part === null && shown.only === null && parts.length > 0 && shown.items.length > 0 && <h2 className='mt-10 text-lg font-medium'>All days</h2>}
          <Itinerary data={shown} base={base} me={trip?.me ?? null} lastDay={trip?.days.last ?? null} />
          {part !== null && <PartFoot part={part} canEdit={trip?.canEdit ?? false} empty={partEmpty} several={shown.lanes.length > 1} />}
        </>,
        days,
      )}
      {notice !== null && <div role='alert' className='fixed inset-x-4 bottom-4 z-40 mx-auto max-w-md rounded-lg border border-destructive bg-card p-4 text-sm text-foreground'>{notice}</div>}
      {(open?.is === 'new-trip' || open?.is === 'edit-trip') && (
        <TripDialog
          trip={trip?.trip ?? null}
          days={trip?.days ?? null}
          id={trip?.id ?? null}
          myName={props.page === 'index' ? props.myName : ''}
          isOwner={trip?.isOwner ?? true}
          onClose={close}
          onSaved={saved}
          onDelete={() => setOpen({ is: 'confirm', title: `Delete ${trip?.title}?`, description: 'This deletes the trip, its plans and its comments for everyone. It cannot be undone.', submit: 'Delete', url: base, leave: true })}
        />
      )}
      {open?.is === 'people' && trip && <PeopleDialog base={base} isOwner={trip.isOwner} canEdit={trip.canEdit} onClose={close} onChanged={() => { void refresh(); }} />}
      {open?.is === 'calendar' && trip && <CalendarDialog base={base} onClose={close} />}
      {open?.is === 'share' && trip && <ShareDialog base={base} title={trip.title} onClose={close} />}
      {open?.is === 'mail' && trip?.mail && <MailDialog base={base} mail={trip.mail} onClose={close} onChanged={refresh} />}
      {open?.is === 'ai-key' && props.page === 'settings' && <AiKeyDialog providers={props.providers} onClose={close} onSaved={saved} />}
      {open?.is === 'shared-ai-key' && props.page === 'settings' && <SharedAiKeyDialog providers={props.providers} saved={props.shared} onClose={close} onSaved={saved} />}
      {open?.is === 'plan' && trip && (
        <PlanDialog
          plan={open.plan}
          draft={open.draft ?? null}
          date={open.date}
          travelers={trip.travelers}
          me={trip.me}
          plans={plans}
          recent={trip.airports ?? NONE}
          parts={parts}
          part={open.part ?? null}
          decides={open.decides ?? null}
          zone={trip.zone}
          onClose={close}
          onSave={(body) => (open.plan
            ? change(open.plan.id, { is: 'edit', before: tidy(open.plan), body, version: open.version, sent: null })
            : change(newId(), { is: 'add', body, sent: null }))}
          onUndecided={online ? (draft) => setOpen({ is: 'open-item', item: null, draft }) : null}
          onDelete={() => { if (open.plan) setOpen({ is: 'delete-plan', plan: open.plan, version: open.version }); }}
        />
      )}
      {open?.is === 'open-item' && trip && (
        <OpenItemDialog
          item={open.item}
          draft={open.draft}
          base={base}
          travelers={trip.travelers}
          parts={parts}
          onClose={close}
          onSaved={saved}
          onRemove={() => { if (open.item) setOpen({ is: 'confirm', title: `Remove ${open.item.title}?`, description: 'Do this when it no longer matters. If you know the answer, press Decide instead.', submit: 'Remove', url: `/open-items/${open.item.id}`, leave: false }); }}
        />
      )}
      {open?.is === 'part' && trip && (
        <PartDialog
          part={open.part}
          base={base}
          travelers={trip.travelers}
          onClose={close}
          onSaved={saved}
          onRemove={() => { if (open.part) setOpen({ is: 'confirm', title: `Remove ${open.part.name}?`, description: 'Its plans stay on the trip.', submit: 'Remove', url: `/parts/${open.part.id}`, leave: false }); }}
        />
      )}
      {open?.is === 'delete-plan' && (
        <FormDialog
          title={`Delete ${open.plan.title}?`}
          description='It cannot be undone.'
          submit='Delete'
          destructive
          onClose={close}
          onSubmit={() => change(open.plan.id, { is: 'delete', body: tidy(open.plan), version: open.version })}
        />
      )}
      {open?.is === 'ride' && <RideDialog ride={open.ride} base={base} me={trip?.me ?? null} onClose={close} onSaved={saved} onStale={() => { void refresh(); }} onDetails={open.plan ? () => setOpen({ is: 'plan', plan: open.plan, version: open.version, date: '' }) : null} />}
      {open?.is === 'confirm' && (
        <FormDialog
          title={open.title}
          description={open.description}
          submit={open.submit}
          destructive
          onClose={close}
          onSubmit={async () => {
            await send('DELETE', open.url);
            if (open.leave) window.location.assign('/trips');
            else await saved();
          }}
        />
      )}
    </>
  );
}
