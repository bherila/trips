import { createRoot } from 'react-dom/client';

import Navbar from '@/components/navbar';

const mount = document.getElementById('navbar');
if (mount) {
  const authenticated = (mount.getAttribute('data-authenticated') || 'false') === 'true';
  const signInUrl = mount.getAttribute('data-sign-in-url') || null;
  const signOutUrl = mount.getAttribute('data-sign-out-url') || '/logout';
  const settingsUrl = mount.getAttribute('data-settings-url') || null;
  const csrfToken = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
  createRoot(mount).render(
    <Navbar authenticated={authenticated} signInUrl={signInUrl} settingsUrl={settingsUrl} signOutUrl={signOutUrl} csrfToken={csrfToken} />,
  );
}
