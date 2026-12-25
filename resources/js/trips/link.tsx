import * as React from 'react';

import { send } from './api';
import { TextField } from './form';

/** A secret address the server makes, tells and turns off at one URL. */
export function useLink(path: string) {
  /** Undefined until the server has said. */
  const [url, setUrl] = React.useState<string | null>();
  const [busy, setBusy] = React.useState(false);
  const [error, setError] = React.useState<string | null>(null);

  const ask = React.useCallback(async (method: 'GET' | 'POST' | 'DELETE') => {
    setBusy(true);
    setError(null);
    try {
      setUrl((await send<{ url: string | null }>(method, path)).url);
    } catch (problem) {
      setError(problem instanceof Error ? problem.message : 'That did not work. Try again.');
    }
    setBusy(false);
  }, [path]);
  React.useEffect(() => { void ask('GET'); }, [ask]);

  return { url, busy, error, ask };
}

interface LinkFieldProps { label: string; url: string }

/** The address, to copy. */
export function LinkField({ label, url }: LinkFieldProps) {
  /** The address that was copied: a new one was not. */
  const [copied, setCopied] = React.useState<string | null>(null);
  const [failed, setFailed] = React.useState(false);

  const copy = async () => {
    setFailed(false);
    try {
      await navigator.clipboard.writeText(url);
      setCopied(url);
    } catch {
      setFailed(true);
    }
  };

  return (
    <>
      <div className='flex items-end gap-2'>
        <TextField className='min-w-0 grow' label={label} readOnly value={url} onFocus={(event) => event.target.select()} />
        <button type='button' className='btn' onClick={() => { void copy(); }}>{copied === url ? 'Copied' : 'Copy'}</button>
      </div>
      {failed && <div role='alert' className='text-sm text-destructive'>Could not copy the link. Select it and copy it yourself.</div>}
    </>
  );
}
