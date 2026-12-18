import { useState } from 'react';
import { Pencil, Check, X } from 'lucide-react';
import { api } from '../services/api';

export function ContactNameEditor({ id, name, onSaved }: { id?: number; name?: string | null; onSaved: (name: string) => void }) {
  const [editing, setEditing] = useState(false);
  const [value, setValue] = useState(name || '');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  if (!id) return null;
  if (!editing) return <button type="button" onClick={() => { setValue(name || ''); setError(''); setEditing(true); }} className="mt-2 inline-flex items-center gap-2 rounded-lg border border-[var(--color-border)] px-3 py-2 text-xs font-semibold text-[var(--color-primary)]"><Pencil className="h-4 w-4" />Editar nombre</button>;
  return <form className="mt-3 min-w-0 space-y-2" onSubmit={async event => {
    event.preventDefault();
    if (!value.trim() || busy) return;
    setBusy(true); setError('');
    try { const contact = await api.updateClientName(id, value.trim()); onSaved(contact.name); setEditing(false); }
    catch { setError('No se pudo guardar el nombre. Inténtalo nuevamente.'); }
    finally { setBusy(false); }
  }}>
    <label className="block text-xs font-semibold">Nombre del contacto<input autoFocus required maxLength={255} value={value} onChange={event => setValue(event.target.value)} className="mt-1 w-full min-w-0 rounded-lg border border-[var(--color-border)] bg-[var(--color-background)] px-3 py-2 text-base text-[var(--color-text)]" /></label>
    <div className="flex flex-wrap gap-2"><button type="submit" disabled={busy || !value.trim()} className="inline-flex items-center gap-1 rounded-lg bg-[var(--color-primary)] px-3 py-2 text-sm text-white disabled:opacity-50"><Check className="h-4 w-4" />{busy ? 'Guardando…' : 'Guardar'}</button><button type="button" onClick={() => setEditing(false)} className="inline-flex items-center gap-1 rounded-lg border border-[var(--color-border)] px-3 py-2 text-sm"><X className="h-4 w-4" />Cancelar</button></div>
    {error && <p role="alert" className="text-xs text-[var(--color-danger)]">{error}</p>}
  </form>;
}
