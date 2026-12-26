import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';

import Navbar from '@/components/navbar';
import { forgetPages } from '@/trips/offline/keep';
import { countAll } from '@/trips/offline/waiting';

jest.mock('@/trips/offline/keep', () => ({ forgetPages: jest.fn() }));

const fetchMock = jest.fn();
const button = () => screen.getByRole('button', { name: 'Sign out' });
const confirmed = { ok: true, json: async () => ({ signedOut: true, next: '#signed-out' }) };

beforeEach(() => {
  localStorage.clear();
  localStorage.setItem('trips.waiting.1', '[{"id":"p1"}]');
  fetchMock.mockReset();
  jest.mocked(forgetPages).mockReset().mockResolvedValue();
  Object.assign(globalThis, { fetch: fetchMock, matchMedia: () => ({ matches: false, addEventListener: jest.fn(), removeEventListener: jest.fn() }) });
  jest.spyOn(window, 'confirm').mockReturnValue(true);
  jest.spyOn(window, 'alert').mockImplementation(() => {});
  render(<Navbar authenticated signInUrl={null} signOutUrl='/logout' csrfToken='token' />);
});

afterEach(() => { jest.restoreAllMocks(); });

test('without Wi-Fi, or when the warning is declined, sign-out leaves everything alone', () => {
  const online = jest.spyOn(navigator, 'onLine', 'get').mockReturnValue(false);
  fireEvent.click(button());
  expect(window.alert).toHaveBeenCalledWith(expect.stringContaining('connection'));
  expect(window.confirm).not.toHaveBeenCalled();
  online.mockRestore();
  jest.mocked(window.confirm).mockReturnValue(false);
  fireEvent.click(button());
  expect(window.confirm).toHaveBeenCalledWith(expect.stringContaining('not sent'));
  expect(fetchMock).not.toHaveBeenCalled();
  expect(countAll()).toBe(1);
  expect(forgetPages).not.toHaveBeenCalled();
});

test.each([
  { ok: true, json: async () => JSON.parse('<html>Wi-Fi</html>') },
  { ok: true, json: async () => ({ next: '/' }) },
  { ...confirmed, redirected: true },
  { ...confirmed, ok: false },
])('an unconfirmed sign-out preserves saved trips and edits (%#)', async (response) => {
  fetchMock.mockResolvedValueOnce(response);
  fireEvent.click(button());
  await waitFor(() => expect(window.alert).toHaveBeenCalledWith(expect.stringContaining('still on this device')));
  expect(countAll()).toBe(1);
  expect(forgetPages).not.toHaveBeenCalled();
  expect(button()).toBeEnabled();
});

test('a stalled response leaves changes intact and the button available to retry', async () => {
  jest.useFakeTimers();
  try {
    fetchMock.mockImplementationOnce(async (_url: string, { signal }: RequestInit) => ({
      ok: true, json: () => new Promise((_resolve, reject) => signal?.addEventListener('abort', () => reject(new Error('timeout')))),
    }));
    fireEvent.click(button());
    expect(screen.getByRole('button', { name: 'Signing out…' })).toBeDisabled();
    await act(async () => { await jest.advanceTimersByTimeAsync(6000); });
    expect(button()).toBeEnabled();
    expect(countAll()).toBe(1);
    expect(forgetPages).not.toHaveBeenCalled();
  } finally {
    jest.useRealTimers();
  }
});

test('only an acknowledged sign-out clears the confirmed changes and saved pages', async () => {
  fetchMock.mockResolvedValueOnce(confirmed);
  fireEvent.click(button());
  expect(countAll()).toBe(1);
  expect(fetchMock).toHaveBeenCalledWith('/logout', expect.objectContaining({ method: 'POST', headers: expect.objectContaining({ 'X-Trips-Sign-Out': '1', 'X-CSRF-TOKEN': 'token' }) }));
  await waitFor(() => expect(forgetPages).toHaveBeenCalledWith(true));
  expect(countAll()).toBe(0);
  expect(window.location.hash).toBe('#signed-out');
});

test('an edit in another tab during sign-out was never confirmed for deletion', async () => {
  fetchMock.mockResolvedValueOnce(confirmed);
  fireEvent.click(button());
  localStorage.setItem('trips.waiting.1', '[{"id":"p1","rev":1}]');
  await waitFor(() => expect(forgetPages).toHaveBeenCalledWith(true));
  expect(countAll()).toBe(1);
  expect(window.alert).toHaveBeenCalledWith(expect.stringContaining('during sign-out'));
});
