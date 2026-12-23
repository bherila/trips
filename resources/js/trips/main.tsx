import { createRoot } from 'react-dom/client';

import { Comments } from './Comments';
import { prefetchOnIntent } from './live';
import { PageActions } from './PageActions';
import type { Comment, PageProps } from './types';

const app = document.getElementById('trip-app');
if (app?.dataset.props) {
  createRoot(app).render(<PageActions initial={JSON.parse(app.dataset.props) as PageProps} />);
}

const comments = document.getElementById('comments');
if (comments?.dataset.comments) {
  createRoot(comments).render(
    <Comments base={comments.dataset.base ?? ''} isOwner={comments.dataset.owner === 'true'} emails={comments.dataset.emails === 'true'} initial={JSON.parse(comments.dataset.comments) as Comment[]} />,
  );
}

prefetchOnIntent();
