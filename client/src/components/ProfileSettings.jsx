import { useState } from 'react';
import { ImageUp } from 'lucide-react';
import { api } from '../lib/api.js';
import { useAuth } from '../lib/auth.jsx';
import Avatar, { AVATAR_COLORS, AVATAR_ICONS } from './Avatar.jsx';
import PasswordInput from './PasswordInput.jsx';

const input =
  'w-full rounded-md bg-neutral-900 px-3 py-2 text-sm outline-none ring-1 ring-white/10 placeholder:text-neutral-600 focus:ring-white/30';
const button =
  'inline-flex items-center gap-1.5 rounded-md bg-white px-4 py-2 text-sm font-medium text-black transition-colors duration-150 hover:bg-neutral-200 disabled:opacity-50';
// Settings rows: what it is on the left, the controls on the right (stacked on small screens).
const section = 'grid gap-x-8 gap-y-4 border-t border-white/[0.06] py-8 md:grid-cols-[13rem_minmax(0,1fr)]';
const head = 'md:row-span-3';

function Message({ msg }) {
  if (!msg) return null;
  return <p className={`mt-3 text-sm ${msg.ok ? 'text-emerald-300' : 'text-red-300'}`}>{msg.text}</p>;
}

/** Nickname and picture: shown on "Who's watching?" and in the header. */
export function ProfileSection() {
  const { user, updateUser } = useAuth();
  const [name, setName] = useState(user.display_name);
  const [busy, setBusy] = useState(false);
  const [msg, setMsg] = useState(null);
  const color = user.avatar?.color || AVATAR_COLORS[user.id % AVATAR_COLORS.length];

  const save = async (fields, ok) => {
    setBusy(true);
    setMsg(null);
    try {
      const r = await api.updateProfile(fields);
      updateUser(r.user);
      if (ok) setMsg({ ok: true, text: ok });
    } catch (e) {
      setMsg({ text: e.message });
    } finally {
      setBusy(false);
    }
  };

  const upload = async (e) => {
    const file = e.target.files?.[0];
    e.target.value = '';
    if (!file) return;
    if (file.size > 6 * 1024 * 1024) return setMsg({ text: 'Pictures can be up to 6 MB' });
    setBusy(true);
    setMsg(null);
    try {
      const r = await api.uploadAvatar(file);
      updateUser(r.user);
    } catch (err) {
      setMsg({ text: err.message });
    } finally {
      setBusy(false);
    }
  };

  return (
    <section className={section}>
      <div className={head}>
        <h2 className="text-lg font-medium">Profile</h2>
        <p className="mt-1 text-sm leading-relaxed text-neutral-400">Your nickname and picture on the "Who's watching?" screen.</p>
      </div>

      <div className="flex flex-col gap-5 sm:flex-row">
        <Avatar avatar={user.avatar} name={user.display_name} id={user.id} className="h-24 w-24 shrink-0" rounded="rounded-lg" text="text-4xl" />
        <div className="min-w-0 flex-1 space-y-4">
          <form
            onSubmit={(e) => {
              e.preventDefault();
              save({ display_name: name }, 'Nickname saved.');
            }}
            className="flex max-w-sm gap-2"
          >
            <input value={name} onChange={(e) => setName(e.target.value)} maxLength={30} placeholder="Nickname" aria-label="Nickname" className={input} />
            <button disabled={busy || !name.trim() || name.trim() === user.display_name} className={button}>Save</button>
          </form>

          <div>
            <p className="mb-2 text-sm text-neutral-400">Picture</p>
            <div className="flex flex-wrap gap-2">
              {Object.entries(AVATAR_ICONS).map(([key, Icon]) => (
                <button
                  key={key}
                  disabled={busy}
                  onClick={() => save({ avatar_icon: key, avatar_color: color })}
                  aria-label={key}
                  aria-pressed={user.avatar?.icon === key}
                  className={`grid h-10 w-10 place-items-center rounded-md text-white ring-white transition hover:scale-105 ${user.avatar?.icon === key ? 'ring-2' : ''}`}
                  style={{ backgroundColor: color }}
                >
                  <Icon size={20} strokeWidth={1.75} />
                </button>
              ))}
              <label
                className={`grid h-10 cursor-pointer place-items-center rounded-md px-3 text-sm ring-1 ring-white/20 hover:ring-white/50 ${busy ? 'pointer-events-none opacity-50' : ''}`}
                title="Upload your own picture"
              >
                <span className="inline-flex items-center gap-1.5"><ImageUp size={16} /> Upload</span>
                <input type="file" accept="image/jpeg,image/png,image/gif,image/webp" onChange={upload} className="hidden" />
              </label>
            </div>
          </div>

          {!user.avatar?.url && (
            <div>
              <p className="mb-2 text-sm text-neutral-400">Colour</p>
              <div className="flex flex-wrap gap-2">
                {AVATAR_COLORS.map((c) => (
                  <button
                    key={c}
                    disabled={busy}
                    onClick={() => save({ avatar_color: c })}
                    aria-label={`Colour ${c}`}
                    aria-pressed={color === c}
                    className={`h-7 w-7 rounded-full ring-offset-2 ring-offset-neutral-950 ${color === c ? 'ring-2 ring-white' : ''}`}
                    style={{ backgroundColor: c }}
                  />
                ))}
              </div>
            </div>
          )}
        </div>
      </div>
      <Message msg={msg} />
    </section>
  );
}

/** Unlock with a PIN or the password after picking your tile. */
export function UnlockSection() {
  const { user, updateUser } = useAuth();
  const [method, setMethod] = useState(user.unlock);
  const [pin, setPin] = useState('');
  const [repeat, setRepeat] = useState('');
  const [current, setCurrent] = useState('');
  const [busy, setBusy] = useState(false);
  const [msg, setMsg] = useState(null);

  const changingPin = method === 'pin' && (pin !== '' || !user.has_pin || user.unlock !== 'pin');
  const unchanged = method === user.unlock && pin === '';

  const submit = async (e) => {
    e.preventDefault();
    if (changingPin && pin !== repeat) return setMsg({ text: 'The PINs do not match' });
    setBusy(true);
    setMsg(null);
    try {
      const r = await api.setUnlock({ current_password: current, method, ...(method === 'pin' && pin ? { pin } : {}) });
      updateUser(r.user);
      setPin('');
      setRepeat('');
      setCurrent('');
      setMsg({ ok: true, text: method === 'pin' ? 'PIN saved. Use it after picking your profile.' : 'You now sign in with your password.' });
    } catch (err) {
      setMsg({ text: err.message });
    } finally {
      setBusy(false);
    }
  };

  const digits = (set) => (e) => set(e.target.value.replace(/\D/g, '').slice(0, 6));

  return (
    <section className={section}>
      <div className={head}>
        <h2 className="text-lg font-medium">Sign-in</h2>
        <p className="mt-1 text-sm leading-relaxed text-neutral-400">
          What to ask for after you pick your profile. A PIN is quicker; after 5 wrong tries the PIN locks for 12 hours
          and only your password works until then.
        </p>
      </div>
      <form onSubmit={submit} className="grid max-w-sm gap-3">
        <div className="flex gap-2 text-sm" role="radiogroup">
          {[['pin', 'PIN'], ['password', 'Password']].map(([key, label]) => (
            <button
              key={key}
              type="button"
              role="radio"
              aria-checked={method === key}
              onClick={() => setMethod(key)}
              className={`rounded-md px-4 py-1.5 ring-1 transition-[box-shadow,color,background-color] duration-150 ${method === key ? 'bg-white text-black ring-white' : 'text-neutral-300 ring-white/20 hover:ring-white/50'}`}
            >
              {label}
            </button>
          ))}
        </div>
        {method === 'pin' && (
          <>
            <input type="password" inputMode="numeric" autoComplete="off" placeholder={user.has_pin && user.unlock === 'pin' ? 'New PIN (leave empty to keep)' : 'PIN (4 to 6 digits)'} value={pin} onChange={digits(setPin)} className={input} />
            {pin !== '' && <input type="password" inputMode="numeric" autoComplete="off" placeholder="Repeat PIN" value={repeat} onChange={digits(setRepeat)} className={input} />}
          </>
        )}
        <PasswordInput autoComplete="current-password" placeholder="Current password, to confirm" value={current} onChange={(e) => setCurrent(e.target.value)} className={input} required />
        <div>
          <button disabled={busy || unchanged || (changingPin && pin.length < 4)} className={button}>Save</button>
        </div>
      </form>
      <Message msg={msg} />
    </section>
  );
}
