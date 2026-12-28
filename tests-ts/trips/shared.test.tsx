import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';

import { PageActions } from '@/trips/PageActions';

test('a trip shared by a link can be taken off the list', async () => {
  document.body.innerHTML = '<div id="live"><button data-action="forget-shared" data-title="Christmas" data-url="/shared-trips/t1">Remove from my list</button></div>';
  const fetchMock = jest.fn().mockResolvedValue({ ok: true, status: 204, redirected: false, text: async () => '' });
  globalThis.fetch = fetchMock;
  render(<PageActions initial={{ page: 'index', myName: 'Mary' }} />);
  fireEvent.click(screen.getByRole('button', { name: 'Remove from my list' }));
  expect(screen.getByRole('dialog', { name: 'Remove Christmas from your list?' })).toHaveTextContent('Opening the link again puts it back here.');
  await act(async () => { fireEvent.click(screen.getByRole('button', { name: 'Remove' })); });
  await waitFor(() => expect(fetchMock).toHaveBeenCalledWith('/shared-trips/t1', expect.objectContaining({ method: 'DELETE' })));
});
