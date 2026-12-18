import { useEffect, useState } from 'react';
import axios from 'axios';
import { API_BASE_URL } from '../../config/api';

type Article = { id?: number; title: string; answer: string; keywords: string; source: string; published: boolean; valid_from: string; valid_until: string };
const blank = (): Article => ({ title: '', answer: '', keywords: '', source: '', published: false, valid_from: '', valid_until: '' });
const url = API_BASE_URL + '/knowledge-articles';
const field = 'mt-1 w-full rounded-lg border border-[var(--color-border)] bg-[var(--color-background)] px-3 py-2 text-sm';

export default function KnowledgeSection() {
  const [articles, setArticles] = useState<Article[]>([]);
  const [draft, setDraft] = useState<Article>(blank);
  const [notice, setNotice] = useState('');
  const [busy, setBusy] = useState(false);
  const load = async () => { const {data} = await axios.get(url); setArticles(data.data); };
  useEffect(() => { void load().catch(() => setNotice('No se pudo cargar el conocimiento.')); }, []);
  const perform = async (fn: () => Promise<void>) => {
    setBusy(true); setNotice('');
    try { await fn(); } catch { setNotice('No se completó la operación. Verifica los datos o el proveedor de embeddings.'); }
    finally { setBusy(false); }
  };
  return <section className="mt-6 rounded-lg border border-[var(--color-border)] bg-[var(--color-surface)] p-5">
    <h2 className="font-bold">Base de conocimiento</h2>
    <label className="mt-3 block text-sm">Importar PDF, DOCX o TXT como borradores
      <input className={field} type="file" accept=".pdf,.docx,.txt" disabled={busy} onChange={e => {
        const file = e.target.files?.[0];
        if (!file) return;
        const data = new FormData();
        data.append('document', file);
        data.append('title', file.name.replace(/\.[^.]+$/, '').slice(0, 150));
        void perform(async () => { const response = await axios.post(url+'/import', data); await load(); setNotice(response.data.drafts+' borradores importados para revisión.'); });
        e.target.value = '';
      }}/>
    </label>
    {notice && <p role="status" className="mt-3 text-sm">{notice}</p>}
    <div className="mt-4 grid gap-3 md:grid-cols-2">
      {(['title','keywords','source'] as const).map((key, i) => <label key={key} className="text-sm">{['Título','Palabras clave','Fuente institucional'][i]}<input className={field} value={draft[key] || ''} onChange={e => setDraft({...draft,[key]:e.target.value})}/></label>)}
      <label className="text-sm md:col-span-2">Respuesta aprobada<textarea className={field} rows={5} value={draft.answer} onChange={e => setDraft({...draft,answer:e.target.value})}/></label>
      {(['valid_from','valid_until'] as const).map((key, i) => <label key={key} className="text-sm">{['Vigente desde','Vigente hasta'][i]}<input className={field} type="date" value={draft[key]?.slice(0,10)||''} onChange={e => setDraft({...draft,[key]:e.target.value})}/></label>)}
      <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={draft.published} onChange={e => setDraft({...draft,published:e.target.checked})}/> Publicado</label>
    </div>
    <div className="mt-3 flex gap-3">
      <button disabled={busy || !draft.title || !draft.answer} className="rounded-lg bg-[var(--color-primary)] px-3 py-2 text-sm text-white disabled:opacity-50" onClick={() => void perform(async () => {
        const data = {...draft,valid_from:draft.valid_from||null,valid_until:draft.valid_until||null};
        if (draft.id) await axios.patch(url+'/'+draft.id,data); else await axios.post(url,data);
        setDraft(blank()); await load(); setNotice('Artículo guardado.');
      })}>Guardar artículo</button>
      <button onClick={() => setDraft(blank())} className="text-sm">Nuevo</button>
    </div>
    {articles.map(a => <div key={a.id} className="mt-3 flex flex-wrap items-center justify-between gap-2 border-t border-[var(--color-border)] pt-3 text-sm">
      <span>{a.title} · {a.published ? 'Publicado' : 'Borrador'}</span>
      <div className="flex items-center gap-3">
        <button onClick={() => setDraft(a)} className="text-[var(--color-primary)]">Editar</button>
        <button disabled={busy || !a.published} className="text-[var(--color-primary)] disabled:opacity-50" onClick={() => void perform(async () => { await axios.post(url+'/'+a.id+'/index'); setNotice('Índice semántico actualizado.'); })}>Indexar</button>
      </div>
    </div>)}
  </section>;
}
