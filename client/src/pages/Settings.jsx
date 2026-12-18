import { useEffect, useState } from 'react';
import { Link } from 'react-router';
import { ChevronRight, Download, Upload } from 'lucide-react';
import { api } from '../lib/api.js';
import { useAuth } from '../lib/auth.jsx';
import SettingsTabs from '../components/SettingsTabs.jsx';
import { ProfileSection, UnlockSection } from '../components/ProfileSettings.jsx';
import PasswordInput from '../components/PasswordInput.jsx';

const input =
  'w-full rounded-md bg-neutral-900 px-3 py-2 text-sm outline-none ring-1 ring-white/10 placeholder:text-neutral-600 focus:ring-white/30';
const button =
  'inline-flex items-center gap-1.5 rounded-md bg-white px-4 py-2 text-sm font-medium text-black transition-colors duration-150 hover:bg-neutral-200 disabled:opacity-50';

function Section({ title, children, description }) {
  return (
    <section className="grid gap-x-8 gap-y-4 border-t border-white/[0.06] py-8 md:grid-cols-[13rem_minmax(0,1fr)]">
      <div>
        <h2 className="text-lg font-medium">{title}</h2>
        {description && <p className="mt-1 text-sm leading-relaxed text-neutral-400">{description}</p>}
      </div>
      <div>{children}</div>
    </section>
  );
}

function Message({ msg }) {
  if (!msg) return null;
  return <p className={`mt-3 text-sm ${msg.ok ? 'text-emerald-300' : 'text-red-300'}`}>{msg.text}</p>;
}

function WatchedThreshold() {
  const [value, setValue] = useState(null);
  const [saved, setSaved] = useState(null);
  const [msg, setMsg] = useState(null);

  useEffect(() => {
    api.settings().then((s) => {
      setValue(Math.round(s.watched_threshold * 100));
      setSaved(Math.round(s.watched_threshold * 100));
    }, (e) => setMsg({ text: e.message }));
  }, []);

  const save = async () => {
    try {
      const s = await api.saveSettings({ watched_threshold: value / 100 });
      setSaved(Math.round(s.watched_threshold * 100));
      setMsg({ ok: true, text: 'Saved.' });
    } catch (e) {
      setMsg({ text: e.message });
    }
  };

  return (
    <Section title="Playback" description="When an episode or movie counts as watched (and is sent to AniList, MyAnimeList or Trakt).">
      {value === null ? (
        <p className="text-sm text-neutral-500">Loading…</p>
      ) : (
        <div className="flex flex-wrap items-center gap-4">
          <input
            type="range"
            min="50"
            max="100"
            step="5"
            value={value}
            onChange={(e) => setValue(Number(e.target.value))}
            className="w-56 accent-[var(--color-accent)]"
            aria-label="Watched threshold"
          />
          <span className="w-28 text-sm text-neutral-200">At {value}% watched</span>
          <button onClick={save} disabled={value === saved} className={button}>
            Save
          </button>
        </div>
      )}
      <Message msg={msg} />
    </Section>
  );
}

function ChangePassword() {
  const [current, setCurrent] = useState('');
  const [next, setNext] = useState('');
  const [repeat, setRepeat] = useState('');
  const [busy, setBusy] = useState(false);
  const [msg, setMsg] = useState(null);

  const submit = async (e) => {
    e.preventDefault();
    if (next !== repeat) return setMsg({ text: 'The new passwords do not match.' });
    setBusy(true);
    setMsg(null);
    try {
      await api.changePassword(current, next);
      setCurrent('');
      setNext('');
      setRepeat('');
      setMsg({ ok: true, text: 'Password changed. Other devices have been logged out.' });
    } catch (err) {
      setMsg({ text: err.message });
    } finally {
      setBusy(false);
    }
  };

  return (
    <Section title="Password">
      <form onSubmit={submit} className="grid max-w-sm gap-3">
        <PasswordInput autoComplete="current-password" placeholder="Current password" value={current} onChange={(e) => setCurrent(e.target.value)} className={input} required />
        <PasswordInput autoComplete="new-password" placeholder="New password (10+ characters)" value={next} onChange={(e) => setNext(e.target.value)} className={input} minLength={10} required />
        <PasswordInput autoComplete="new-password" placeholder="Repeat new password" value={repeat} onChange={(e) => setRepeat(e.target.value)} className={input} minLength={10} required />
        <div>
          <button disabled={busy} className={button}>Change password</button>
        </div>
      </form>
      <Message msg={msg} />
    </Section>
  );
}

function YourData() {
  const [busy, setBusy] = useState('');
  const [msg, setMsg] = useState(null);

  const download = async () => {
    setBusy('export');
    setMsg(null);
    try {
      const data = await api.exportData();
      const url = URL.createObjectURL(new Blob([JSON.stringify(data, null, 1)], { type: 'application/json' }));
      const a = Object.assign(document.createElement('a'), { href: url, download: `watchtower-${data.username}-${data.exported_at.slice(0, 10)}.json` });
      a.click();
      URL.revokeObjectURL(url);
    } catch (e) {
      setMsg({ text: e.message });
    } finally {
      setBusy('');
    }
  };

  const upload = async (e) => {
    const file = e.target.files?.[0];
    e.target.value = '';
    if (!file) return;
    setBusy('import');
    setMsg(null);
    try {
      const data = JSON.parse(await file.text());
      const r = await api.importData(data);
      const c = r.imported;
      setMsg({ ok: true, text: `Imported ${c.library} new titles, ${c.progress} episode records, ${c.history} history entries and ${c.skip_times} skip times.` });
    } catch (err) {
      setMsg({ text: err instanceof SyntaxError ? 'That file is not valid JSON.' : err.message });
    } finally {
      setBusy('');
    }
  };

  return (
    <Section title="Your data" description="Download everything you've tracked as a JSON file, or merge one back in (highest progress wins; nothing is deleted or sent to AniList, MyAnimeList or Trakt).">
      <div className="flex flex-wrap gap-3">
        <button onClick={download} disabled={!!busy} className={button}>
          <Download size={16} /> {busy === 'export' ? 'Preparing…' : 'Export'}
        </button>
        <label className={`inline-flex cursor-pointer items-center gap-1.5 rounded-md px-4 py-2 text-sm text-neutral-200 ring-1 ring-white/15 transition-[box-shadow] duration-150 hover:ring-white/40 ${busy ? 'pointer-events-none opacity-50' : ''}`}>
          <Upload size={16} /> {busy === 'import' ? 'Importing…' : 'Import'}
          <input type="file" accept="application/json,.json" onChange={upload} className="hidden" />
        </label>
      </div>
      <Message msg={msg} />
    </Section>
  );
}

export default function Settings() {
  const { user } = useAuth();
  return (
    <div className="mx-auto max-w-4xl px-4 py-8 sm:px-6 [&>section:first-of-type]:border-t-0">
      <h1 className="font-display text-4xl leading-none">Settings</h1>
      <div className="mt-5">
        <SettingsTabs />
      </div>

      <ProfileSection />
      <UnlockSection />

      <Section title="Linked accounts" description="Connect AniList, MyAnimeList and Trakt, and see what is waiting to sync.">
        <Link
          to="/sync"
          className="inline-flex items-center gap-1.5 rounded-md px-4 py-2 text-sm text-neutral-200 ring-1 ring-white/15 transition-[box-shadow] duration-150 hover:ring-white/40"
        >
          Open sync <ChevronRight size={16} />
        </Link>
      </Section>

      <WatchedThreshold />
      <ChangePassword />
      <YourData />
    </div>
  );
}
