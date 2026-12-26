import { fireEvent, render, screen, waitFor } from '@testing-library/react';

import { PageActions } from '@/trips/PageActions';

test('clearing diagnostics requires confirmation and sends no user or trip selector', async () => {
  const fetchMock = jest.fn()
    .mockResolvedValueOnce({ ok: true, status: 204, text: async () => '' })
    .mockResolvedValueOnce({ ok: true, status: 200, text: async () => '<div id="live">Updated</div>' });
  globalThis.fetch = fetchMock;
  document.body.innerHTML = '<div id="live"><button data-action="clear-history">Delete my history</button></div>';
  render(<PageActions initial={{ page: 'settings', providers: {}, shared: null }} />);
  fireEvent.click(screen.getByText('Delete my history'));
  const confirm = await screen.findByRole('button', { name: 'Delete history' });
  expect(fetchMock).not.toHaveBeenCalled();
  fireEvent.click(confirm);
  await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
  expect(fetchMock.mock.calls[0][0]).toBe('/request-history');
  expect(fetchMock.mock.calls[0][1].method).toBe('DELETE');
  expect(fetchMock.mock.calls[0][1].body).toBeUndefined();
});
