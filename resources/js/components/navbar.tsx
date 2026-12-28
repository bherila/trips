import { Laptop, Moon, Sun } from 'lucide-react';
import * as React from 'react';
import { useEffect, useRef, useState } from 'react';

import { forgetPages } from '@/trips/offline/keep';
import { countAll, dropEverything, pendingCopies } from '@/trips/offline/waiting';

import { ToolboxLink } from './ToolboxLink';

interface NavbarProps {
  authenticated: boolean;
  /** The sign-in page, or null when this application has no identity provider client yet. */
  signInUrl: string | null;
  /** The settings page, or null while there is nothing to set. */
  settingsUrl?: string | null;
  signOutUrl: string;
  csrfToken: string;
}

type ThemeMode = 'system' | 'dark' | 'light';

function applyTheme(mode: ThemeMode) {
  const root = document.documentElement;
  const prefersDark = window.matchMedia('(prefers-color-scheme: dark)').matches;
  const isDark = mode === 'dark' || (mode === 'system' && prefersDark);
  root.classList.toggle('dark', isDark);
}

export default function Navbar({ authenticated, signInUrl, settingsUrl = null, signOutUrl, csrfToken }: NavbarProps) {
  const [signingOut, setSigningOut] = useState(false);

  async function signOut(event: React.FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (signingOut) return;
    if (!navigator.onLine) return window.alert('You need a connection to sign out.');
    const confirmed = pendingCopies();
    const count = countAll();
    if (count > 0 && !window.confirm(`${count === 1 ? 'A change was' : `${count} changes were`} not sent yet. Sign out and delete ${count === 1 ? 'it' : 'them'}?`)) return;

    setSigningOut(true);
    const stop = new AbortController();
    const timer = setTimeout(() => stop.abort(), 6000);
    let next: URL;
    try {
      // A Wi-Fi sign-in page can answer with 200. Wait for Trips itself to confirm.
      const response = await fetch(signOutUrl, {
        method: 'POST', credentials: 'same-origin', redirect: 'error', signal: stop.signal,
        headers: {
          Accept: 'application/json', 'X-Trips-Sign-Out': '1',
          'X-CSRF-TOKEN': document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content || csrfToken,
        },
      });
      if (!response.ok || response.redirected) throw new Error();
      const answer = await response.json() as { signedOut?: boolean; next?: string };
      if (answer.signedOut !== true || typeof answer.next !== 'string' || !answer.next) throw new Error();
      next = new URL(answer.next, window.location.href);
      if (next.protocol !== 'https:' && next.origin !== window.location.origin) throw new Error();
    } catch {
      setSigningOut(false);
      return window.alert('Could not confirm sign-out. Your saved trips and unsent changes are still on this device. Check your connection and reload Trips.');
    } finally {
      clearTimeout(timer);
    }

    try {
      dropEverything(confirmed);
      await forgetPages(true);
      if (countAll() > 0) window.alert('Changes made during sign-out are still on this device. Sign in again to send them.');
    } catch {
      window.alert('You signed out of Trips, but some data may still be on this device. Clear site data before sharing it.');
    }
    window.location.replace(next.href);
  }

  const [toolsOpen, setToolsOpen] = useState(false);
  const toolsRef = useRef<HTMLLIElement | null>(null);
  const [theme, setTheme] = useState<ThemeMode>(() => (localStorage.getItem('theme') as ThemeMode) || 'system');

  useEffect(() => {
    applyTheme(theme);
    localStorage.setItem('theme', theme);
  }, [theme]);

  useEffect(() => {
    const handler = (e: MouseEvent) => {
      if (!toolsRef.current) return;
      if (!toolsRef.current.contains(e.target as Node)) setToolsOpen(false);
    };
    document.addEventListener('mousedown', handler);
    return () => document.removeEventListener('mousedown', handler);
  }, []);

  useEffect(() => {
    const mq = window.matchMedia('(prefers-color-scheme: dark)');
    const onChange = () => {
      const saved = (localStorage.getItem('theme') as ThemeMode) || 'system';
      if (saved === 'system') applyTheme('system');
    };
    mq.addEventListener('change', onChange);
    return () => mq.removeEventListener('change', onChange);
  }, []);

  return (
    <nav className='mx-auto max-w-7xl px-3 py-1 flex items-center justify-between gap-2 sm:px-4 sm:gap-4'>
      {/* Left: Branding + Main nav */}
      <div className='flex shrink-0 flex-col items-start leading-tight'>
        <a href='/' className='select-none'>
          <span className='text-lg font-semibold tracking-tight text-foreground'>Trips</span>
        </a>
        <ToolboxLink />
      </div>

      {/* Right: Theme toggle */}
      <div className='flex items-center gap-2 sm:gap-3'>
        {/* Tri-state theme toggle */}
        <div className='inline-flex items-center overflow-hidden rounded-md border border-gray-200 dark:border-[#3E3E3A]'>
          <button
            type='button'
            onClick={() => setTheme('system')}
            className={`px-2 py-1.5 hover:bg-gray-50 dark:hover:bg-[#1f1f1e] ${
              theme === 'system'
                ? 'bg-gray-900 text-white dark:bg-[#262625] dark:text-gray-50'
                : 'text-gray-500 dark:text-gray-400'
            }`}
            title='System'
            aria-pressed={theme === 'system'}
          >
            <Laptop className='w-4 h-4' />
          </button>
          <button
            type='button'
            onClick={() => setTheme('dark')}
            className={`px-2 py-1.5 hover:bg-gray-50 dark:hover:bg-[#1f1f1e] ${
              theme === 'dark'
                ? 'bg-gray-900 text-white dark:bg-[#262625] dark:text-gray-50'
                : 'text-gray-500 dark:text-gray-400'
            }`}
            title='Dark'
            aria-pressed={theme === 'dark'}
          >
            <Moon className='w-4 h-4' />
          </button>
          <button
            type='button'
            onClick={() => setTheme('light')}
            className={`px-2 py-1.5 hover:bg-gray-50 dark:hover:bg-[#1f1f1e] ${
              theme === 'light'
                ? 'bg-gray-900 text-white dark:bg-[#262625] dark:text-gray-50'
                : 'text-gray-500 dark:text-gray-400'
            }`}
            title='Light'
            aria-pressed={theme === 'light'}
          >
            <Sun className='w-4 h-4' />
          </button>
        </div>

        {authenticated && settingsUrl !== null && <a className='text-sm hover:underline underline-offset-4' href={settingsUrl}>Settings</a>}
        {authenticated ? (
          <form method='post' action={signOutUrl} onSubmit={(event) => { void signOut(event); }}>
            <input type='hidden' name='_token' value={csrfToken} />
            <button type='submit' disabled={signingOut} className='text-sm hover:underline underline-offset-4'>{signingOut ? 'Signing out…' : 'Sign out'}</button>
          </form>
        ) : signInUrl !== null ? (
          <a className='text-sm hover:underline underline-offset-4' href={signInUrl}>Sign in</a>
        ) : null}
      </div>
    </nav>
  );
}
