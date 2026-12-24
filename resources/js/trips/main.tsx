import { createRoot } from 'react-dom/client';

import { Comments } from './Comments';
import { prefetchOnIntent } from './live';
import { start } from './offline/sync';
import { SyncBar } from './offline/SyncBar';
import { PageActions } from './PageActions';
import type { Comment, PageProps } from './types';

const bar = document.getElementById('sync');
if (bar) {
  start(bar.dataset);
  createRoot(bar).render(<SyncBar />);
}

const app = document.getElementById('trip-app');
if (app?.dataset.props) {
  createRoot(app).render(<PageActions initial={JSON.parse(app.dataset.props) as PageProps} />);
}

const comments = document.getElementById('comments');
if (comments?.dataset.comments) {
  createRoot(comments).render(
    <Comments base={comments.dataset.base ?? ''} title={document.querySelector('h1')?.textContent ?? ''} isOwner={comments.dataset.owner === 'true'} emails={comments.dataset.emails === 'true'} rideEmails={comments.dataset.rideEmails ? comments.dataset.rideEmails === 'true' : null} initial={JSON.parse(comments.dataset.comments) as Comment[]} />,
  );
}

prefetchOnIntent();
