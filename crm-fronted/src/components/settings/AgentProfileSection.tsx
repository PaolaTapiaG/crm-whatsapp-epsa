import { useEffect, useState } from 'react';
import axios from 'axios';
import { Bot, Play, RotateCcw, Save } from 'lucide-react';
import { API_BASE_URL } from '../../config/api';

type Profile = {
  mode: string;
  name: string;
  personality: string;
  tone: string;
  formality: string;
  institutional_rules: string;
  handoff_rules: string;
  after_hours_message: string;
  history_limit: number;
  temperature: number;
  max_tokens: number;
};
type Version = { id: number; created_at: string; configuration: Profile };
const field = 'mt-1 w-full rounded-lg border border-[var(--color-border)] bg-[var(--color-background)] px-3 py-2 text-sm';
const button = 'inline-flex items-center gap-2 rounded-lg bg-[var(--color-primary)] px-4 py-2 text-sm font-semibold text-white disabled:opacity-50';
const endpoint = API_BASE_URL + '/agent-profile';

export default function AgentProfileSection() {
  const [profile, setProfile] = useState<Profile>();
  const [versions, setVersions] = useState<Version[]>([]);
  const [metrics, setMetrics] = useState<Record<string, number>>({});
  const [question, setQuestion] = useState('');
  const [answer, setAnswer] = useState('');
  const [notice, setNotice] = useState('');
  const [busy, setBusy] = useState(false);

  async function load() {
    const { data } = await axios.get(endpoint);
    setProfile(data.configuration);
    setVersions(data.versions);
    setMetrics(data.metrics?.drafts || {});
  }
  useEffect(() => { void load().catch(() => setNotice('No se pudo cargar la configuración del agente.')); }, []);

  async function perform(action: () => Promise<void>) {
    setBusy(true);
    setNotice('');
    try { await action(); } catch { setNotice('No fue posible completar la operación. Revisa la conexión y la configuración del proveedor.'); }
    finally { setBusy(false); }
  }

  return <section className="mt-6 rounded-lg border border-[var(--color-border)] bg-[var(--color-surface)] p-5">
    <h2 className="flex items-center gap-2 font-bold"><Bot size={20} /> Agente de inteligencia artificial</h2>
    {notice && <p role="status" className="my-3 text-sm">{notice}</p>}
    {profile && <>
      <div className="mt-3 flex flex-wrap gap-3 text-sm">
        <span>Pendientes: {metrics.pending || 0}</span><span>Enviados: {metrics.sent || 0}</span><span>Descartados: {metrics.discarded || 0}</span><span>Inciertos: {metrics.uncertain || 0}</span>
      </div>
      <div className="mt-4 grid gap-4 md:grid-cols-2">
        <label className="text-sm">Nombre<input className={field} value={profile.name} onChange={e => setProfile({...profile, name: e.target.value})}/></label>
        <label className="text-sm">Modo<select className={field} value={profile.mode} onChange={e => setProfile({...profile, mode: e.target.value})}>
          <option value="off">Desactivado</option><option value="supervised">Supervisado</option><option value="semi_autonomous">Semiautónomo</option><option value="autonomous">Autónomo</option><option value="legacy">Flujo anterior</option>
        </select></label>
        <label className="text-sm md:col-span-2">Personalidad e instrucciones de comunicación<textarea className={field} rows={5} maxLength={3000} value={profile.personality} onChange={e => setProfile({...profile, personality: e.target.value})}/></label>
        <label className="text-sm">Tono<input className={field} value={profile.tone} onChange={e => setProfile({...profile,tone:e.target.value})}/></label>
        <label className="text-sm">Formalidad<select className={field} value={profile.formality} onChange={e => setProfile({...profile,formality:e.target.value})}><option value="neutral">Neutral</option><option value="formal">Formal</option><option value="informal">Cercana</option></select></label>
        {(['institutional_rules','handoff_rules'] as const).map((key,i) => <label key={key} className="text-sm md:col-span-2">{i === 0 ? 'Reglas institucionales y límites' : 'Condiciones adicionales de derivación'}<textarea className={field} rows={3} value={profile[key] || ''} onChange={e => setProfile({...profile,[key]:e.target.value})}/></label>)}
        <label className="text-sm">Temperatura<input className={field} type="number" min={0} max={1} step={0.05} value={profile.temperature} onChange={e => setProfile({...profile, temperature: +e.target.value})}/></label>
        <label className="text-sm">Límite de tokens<input className={field} type="number" min={128} max={800} value={profile.max_tokens} onChange={e => setProfile({...profile, max_tokens: +e.target.value})}/></label>
        <label className="text-sm">Mensajes de contexto<input className={field} type="number" min={5} max={30} value={profile.history_limit} onChange={e => setProfile({...profile, history_limit: +e.target.value})}/></label>
      </div>
      <button className={button+' mt-4'} disabled={busy} onClick={() => void perform(async () => { await axios.post(endpoint, profile); await load(); setNotice('Versión guardada.'); })}><Save size={16}/> Guardar versión</button>
      <h3 className="mt-6 font-semibold">Historial de versiones</h3>
      {versions.map(version => <div key={version.id} className="flex flex-wrap items-center justify-between gap-2 border-b border-[var(--color-border)] py-2 text-sm">
        <span>Versión {version.id} · {new Date(version.created_at).toLocaleString()} · {version.configuration.mode}</span>
        <button disabled={busy} className="inline-flex items-center gap-1 text-[var(--color-primary)]" onClick={() => void perform(async () => { await axios.post(endpoint+'/'+version.id+'/restore'); await load(); setNotice('Versión restaurada.'); })}><RotateCcw size={15}/> Restaurar</button>
      </div>)}
      <h3 className="mt-6 font-semibold">Prueba sin envío a WhatsApp</h3>
      <button className={button+' mt-2'} disabled={busy} onClick={() => void perform(async () => {
        const {data} = await axios.post(endpoint+'/memory-diagnostic');
        setNotice('Memoria vectorial: '+data.model+' · '+data.dimensions+' dimensiones · '+data.elapsed_ms+' ms · similitud '+data.similarity);
      })}>Probar memoria vectorial</button>
      <button className={button+' mt-2 ml-2'} disabled={busy} onClick={() => void perform(async () => {
        const {data} = await axios.post(endpoint+'/memory-index', {limit:25});
        setNotice(data.queued+' mensajes pendientes de indexación.');
      })}>Indexar historial</button>
      <textarea className={field} rows={3} value={question} onChange={e => setQuestion(e.target.value)} placeholder="Escribe una consulta de prueba" />
      <button className={button+' mt-2'} disabled={busy || !question.trim()} onClick={() => void perform(async () => { const {data} = await axios.post(endpoint+'/preview', {text: question}); setAnswer(data.body); })}><Play size={16}/> Probar</button>
      {answer && <p className="mt-3 whitespace-pre-wrap rounded-lg bg-[var(--color-background)] p-3 text-sm">{answer}</p>}
    </>}
  </section>;
}
