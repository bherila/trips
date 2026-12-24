import {Laptop, Moon, Sun } from 'lucide-react';
import * as React from 'react';
import { useEffect, useRef, useState } from 'react';

import { forgetPages } from '@/trips/offline/keep';
import { countAll, dropEverything } from '@/trips/offline/waiting';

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

/** Leaves nothing of theirs on the device: saved trips, and what was not sent yet. */
function signOut(event: React.FormEvent<HTMLFormElement>) {
  event.preventDefault();
  const form = event.currentTarget;
  // Without a connection nobody can be signed out, and their trips would be gone.
  if (!navigator.onLine) return window.alert('You need a connection to sign out.');
  const count = countAll();
  if (count > 0 && !window.confirm(`${count === 1 ? 'A change was' : `${count} changes were`} not sent yet. Sign out and delete ${count === 1 ? 'it' : 'them'}?`)) return;
  dropEverything();
  void forgetPages(true).catch(() => {}).then(() => form.submit());
}

export default function Navbar({ authenticated, signInUrl, settingsUrl = null, signOutUrl, csrfToken }: NavbarProps) {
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
    <nav className='mx-auto max-w-7xl px-4 py-3 flex items-center justify-between gap-4'>
      {/* Left: Branding + Main nav */}
      <div className='flex items-center gap-6'>
        <a href='/' className='select-none'>
          <span className='text-lg font-semibold tracking-tight text-foreground'>Trips</span>
        </a>
      </div>

      {/* Right: Theme toggle */}
      <div className='flex items-center gap-3'>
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
          <form method='post' action={signOutUrl} onSubmit={signOut}>
            <input type='hidden' name='_token' value={csrfToken} />
            <button type='submit' className='text-sm hover:underline underline-offset-4'>Sign out</button>
          </form>
        ) : signInUrl !== null ? (
          <a className='text-sm hover:underline underline-offset-4' href={signInUrl}>Sign in</a>
        ) : null}
      </div>
    </nav>
  );
}
