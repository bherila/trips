import * as React from 'react';

import { AiKeyDialog } from './AiKeyDialog';
import { send } from './api';
import { FormDialog, SelectField } from './form';
import { refreshLive } from './live';
import { MailDialog } from './MailDialog';
import { PeopleDialog } from './PeopleDialog';
import { PlanDialog } from './PlanDialog';
import { MergedDialog, TripDialog } from './TripDialog';
import type { OwnTrip, PageProps, Plan } from './types';

type Open =
  | { is: 'new-trip' | 'new-merged' | 'edit-trip' | 'edit-merged' | 'people' | 'add-my-trip' | 'mail' | 'ai-key' }
  | { is: 'plan'; plan: Plan | null; date: string }
  | { is: 'confirm'; title: string; description: string; submit: string; url: string; leave: boolean };

const SIMPLE = ['new-trip', 'new-merged', 'edit-trip', 'edit-merged', 'people', 'add-my-trip', 'mail', 'ai-key'] as const;

interface AddMyTripProps { base: string; trips: OwnTrip[]; onClose: () => void; onSaved: () => Promise<void> }

function AddMyTrip({ base, trips, onClose, onSaved }: AddMyTripProps) {
  const [trip, setTrip] = React.useState(trips[0]?.id ?? '');
  if (trips.length === 0) {
    return (
      <FormDialog title='Add my trip' description='You have no other trip to add. Create your trip first, then come back here.' submit='Go to my trips' onClose={onClose} onSubmit={async () => { window.location.assign('/trips'); }} />
    );
  }

  return (
    <FormDialog
      title='Add my trip'
      description='Everyone here will see its plans, but not its comments. Confirmation numbers and prices stay hidden unless you turned them on for that trip.'
      submit='Add'
      onClose={onClose}
      onSubmit={async () => { await send('POST', `${base}/trips`, { trip_id: trip }); await onSaved(); }}
    >
      <SelectField label='Trip' value={trip} onChange={(event) => setTrip(event.target.value)}>
        {trips.map((own) => <option key={own.id} value={own.id}>{own.title} ({own.traveler})</option>)}
      </SelectField>
    </FormDialog>
  );
}

interface PageActionsProps { initial: PageProps }

/** The dialogs of a page. Buttons are in the server's HTML and carry `data-action`. */
export function PageActions({ initial }: PageActionsProps) {
  const [props, setProps] = React.useState(initial);
  const [open, setOpen] = React.useState<Open | null>(null);
  const [notice, setNotice] = React.useState<string | null>(null);
  const close = () => setOpen(null);
  const base = 'base' in props ? props.base : '';

  const refresh = React.useCallback(async () => {
    const next = await refreshLive();
    if (next !== null) setProps(JSON.parse(next) as PageProps);
  }, []);
  const saved = async () => {
    await refresh();
    close();
  };

  React.useEffect(() => {
    const act = async (button: HTMLButtonElement) => {
      const { action = '', plan, planId = '', edge, date = '', tripId = '', name = '', method, url = '' } = button.dataset;
      const simple = SIMPLE.find((known) => known === action);
      setNotice(null);
      if (simple) setOpen({ is: simple });
      else if (action === 'add-plan') setOpen({ is: 'plan', plan: null, date });
      else if (action === 'edit-plan' && plan) setOpen({ is: 'plan', plan: JSON.parse(plan) as Plan, date });
      else if (action === 'remove-trip') {
        setOpen({ is: 'confirm', title: `Remove ${name}'s trip?`, description: 'It leaves this group trip. The trip itself is not deleted.', submit: 'Remove', url: `${base}/trips/${tripId}`, leave: false });
      } else if (action === 'remove-ai-key') {
        setOpen({ is: 'confirm', title: 'Remove your AI key?', description: 'It is deleted from this site. You can add it again.', submit: 'Remove', url: '/ai-key', leave: false });
      } else if (action === 'offer-ride' || action === 'no-ride-needed' || action === 'email') {
        const label = button.textContent;
        button.disabled = true;
        if (url.endsWith('/read')) button.textContent = 'Reading…';
        try {
          if (action === 'offer-ride') await send('POST', `${base}/rides`, { plan_id: planId, edge });
          else if (action === 'email') await send(method === 'DELETE' ? 'DELETE' : 'POST', url);
          else await send('POST', `/plans/${planId}/no-ride-needed`);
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
  }, [base, refresh]);

  // An email being read finishes on its own, so look again while one is.
  React.useEffect(() => {
    const timer = setInterval(() => {
      if (!document.hidden && document.querySelector('#live [data-email="reading"]')) void refresh();
    }, 10_000);

    return () => clearInterval(timer);
  }, [refresh]);

  const title = 'title' in props ? props.title : '';
  const isOwner = !('isOwner' in props) || props.isOwner;
  const myTrips = 'myTrips' in props ? props.myTrips : [];
  const confirmDelete = (what: string, description: string) => setOpen({ is: 'confirm', title: `Delete ${what}?`, description, submit: 'Delete', url: base, leave: true });

  return (
    <>
      {notice !== null && <div role='alert' className='fixed inset-x-4 bottom-4 z-40 mx-auto max-w-md rounded-lg border border-destructive bg-card p-4 text-sm text-foreground'>{notice}</div>}
      {(open?.is === 'new-trip' || open?.is === 'edit-trip') && (
        <TripDialog
          trip={props.page === 'trip' ? props.trip : null}
          id={props.page === 'trip' ? props.id : null}
          myName={props.page === 'index' ? props.myName : ''}
          isOwner={isOwner}
          onClose={close}
          onSaved={saved}
          onDelete={() => confirmDelete(title, 'This deletes the trip, its plans and its comments for everyone. It cannot be undone.')}
        />
      )}
      {(open?.is === 'new-merged' || open?.is === 'edit-merged') && (
        <MergedDialog
          id={props.page === 'merged' ? props.id : null}
          title={title}
          isOwner={isOwner}
          myTrips={myTrips}
          onClose={close}
          onSaved={saved}
          onDelete={() => confirmDelete(title, 'This deletes the group trip, its shared plans and its comments. Everyone keeps their own trip.')}
        />
      )}
      {open?.is === 'people' && <PeopleDialog base={base} isOwner={isOwner} merged={props.page === 'merged'} onClose={close} onChanged={() => { void refresh(); }} />}
      {open?.is === 'mail' && props.page === 'trip' && props.mail && <MailDialog base={props.base} mail={props.mail} onClose={close} onChanged={refresh} />}
      {open?.is === 'ai-key' && props.page === 'settings' && <AiKeyDialog providers={props.providers} onClose={close} onSaved={saved} />}
      {open?.is === 'add-my-trip' && <AddMyTrip base={base} trips={myTrips} onClose={close} onSaved={saved} />}
      {open?.is === 'plan' && (
        <PlanDialog
          plan={open.plan}
          base={base}
          shared={open.plan ? open.plan.merged_trip_id !== null : props.page === 'merged'}
          date={open.date}
          companions={!('companions' in props) ? [] : props.companions.filter((person) => person.id !== open.plan?.trip_id)}
          onClose={close}
          onSaved={saved}
          onDelete={() => { if (open.plan) setOpen({ is: 'confirm', title: `Delete ${open.plan.title}?`, description: 'It cannot be undone.', submit: 'Delete', url: `/plans/${open.plan.id}`, leave: false }); }}
        />
      )}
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
