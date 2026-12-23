import * as React from 'react';

import { send } from './api';
import { FormDialog, SelectField, TextField } from './form';
import { toCents } from './PlanDialog';
import type { SharedAiKey } from './types';

interface SharedAiKeyDialogProps { providers: Record<string, string>; saved: SharedAiKey | null; onClose: () => void; onSaved: () => Promise<void> }

/** For an administrator: the key everyone else can use, and how much of it. */
export function SharedAiKeyDialog({ providers, saved, onClose, onSaved }: SharedAiKeyDialogProps) {
  const [provider, setProvider] = React.useState(saved?.provider ?? Object.keys(providers)[0] ?? '');
  const [key, setKey] = React.useState('');
  const [limit, setLimit] = React.useState(((saved?.daily_limit_cents ?? 25) / 100).toFixed(2));
  const [errors, setErrors] = React.useState<Record<string, string>>({});
  const keepsKey = saved?.provider === provider;

  return (
    <FormDialog
      title='AI key for everyone'
      description='It reads the emails of people who have not added their own key. It is stored encrypted and never shown again.'
      submit='Save'
      onClose={onClose}
      onErrors={setErrors}
      onSubmit={async () => {
        const cents = toCents(limit);
        if (Number.isNaN(cents)) {
          setErrors({ daily_limit_cents: 'Enter an amount such as 0.25.' });
          throw new Error('Check the daily limit.');
        }
        await send('PUT', '/shared-ai-key', { provider, key: key === '' ? null : key, daily_limit_cents: cents });
        await onSaved();
      }}
    >
      <SelectField label='AI service' value={provider} onChange={(event) => setProvider(event.target.value)} error={errors.provider}>
        {Object.entries(providers).map(([id, name]) => <option key={id} value={id}>{name}</option>)}
      </SelectField>
      <TextField label='API key' type='password' required={!keepsKey} maxLength={400} autoComplete='off' value={key} onChange={(event) => setKey(event.target.value)} error={errors.key} hint={keepsKey ? 'Leave empty to keep the saved key.' : undefined} />
      <TextField label='Daily limit for each person, in US dollars' required inputMode='decimal' value={limit} onChange={(event) => setLimit(event.target.value)} error={errors.daily_limit_cents} />
    </FormDialog>
  );
}
