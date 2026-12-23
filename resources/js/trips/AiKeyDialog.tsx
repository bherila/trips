import * as React from 'react';

import { send } from './api';
import { FormDialog, SelectField, TextField } from './form';

interface AiKeyDialogProps { providers: Record<string, string>; onClose: () => void; onSaved: () => Promise<void> }

/** Saves the signed-in person's own key. The page never gets it back. */
export function AiKeyDialog({ providers, onClose, onSaved }: AiKeyDialogProps) {
  const [provider, setProvider] = React.useState(Object.keys(providers)[0] ?? '');
  const [key, setKey] = React.useState('');
  const [errors, setErrors] = React.useState<Record<string, string>>({});

  return (
    <FormDialog
      title='Your AI key'
      description='It is stored encrypted and never shown again. The AI service charges you for what it reads, usually well under a cent for each email.'
      submit='Save key'
      onClose={onClose}
      onErrors={setErrors}
      onSubmit={async () => { await send('PUT', '/ai-key', { provider, key }); await onSaved(); }}
    >
      <SelectField label='AI service' value={provider} onChange={(event) => setProvider(event.target.value)}>
        {Object.entries(providers).map(([id, name]) => <option key={id} value={id}>{name}</option>)}
      </SelectField>
      <TextField label='API key' type='password' required maxLength={400} autoComplete='off' value={key} onChange={(event) => setKey(event.target.value)} error={errors.key} />
    </FormDialog>
  );
}
