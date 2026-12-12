import { useEffect, useRef, useState } from 'react';
import { ArrowLeft, Lock } from 'lucide-react';
import { api } from '../lib/api.js';
import { useAuth } from '../lib/auth.jsx';
import Avatar from '../components/Avatar.jsx';
import { preloadRecaptcha, recaptchaToken } from '../lib/recaptcha.js';
import PasswordInput from '../components/PasswordInput.jsx';

const input =
  'w-full rounded-md bg-neutral-900 px-3 py-2 outline-none ring-1 ring-white/10 focus:ring-white/40';

/**
 * Behind every login screen: a dimmed picture (client/public/login-bg.jpg, if
 * there is one) under a dark red glow. Without the picture only the glow shows.
 */
function Backdrop({ children }) {
  return (
    <div className="relative isolate grid min-h-screen place-items-center overflow-hidden px-4 py-10">
      <div
        aria-hidden="true"
        className="absolute inset-0 -z-10 bg-cover bg-center opacity-25"
        style={{ backgroundImage: "url('/login-bg.jpg')" }}
      />
      <div
        aria-hidden="true"
        className="absolute inset-0 -z-10"
        style={{
          background:
            'radial-gradient(ellipse 80% 60% at 50% 0%, rgba(229,9,20,0.28), transparent 70%),' +
            'radial-gradient(ellipse 60% 50% at 100% 100%, rgba(229,9,20,0.12), transparent 70%),' +
            'linear-gradient(to bottom, rgba(10,10,10,0.35), rgba(10,10,10,0.92))',
        }}
      />
      {children}
    </div>
  );
}

/**
 * "Who's watching?": every user is a tile. Picking one asks for that user's
 * PIN or password. "Sign in with username" is the old form, for when the list
 * can't load.
 */
export default function Login() {
  const [profiles, setProfiles] = useState(null); // null = loading
  const [picked, setPicked] = useState(null);
  const [classic, setClassic] = useState(false);
  const [siteKey, setSiteKey] = useState(null);
  const { login } = useAuth();

  useEffect(() => {
    api.profiles().then(
      (r) => {
        setProfiles(r.profiles);
        setSiteKey(r.recaptcha_site_key);
        preloadRecaptcha(r.recaptcha_site_key);
      },
      () => {
        setProfiles([]);
        setClassic(true);
      },
    );
  }, []);

  // every sign-in carries a fresh reCAPTCHA token when it's switched on
  const signIn = async (credentials) =>
    login(siteKey ? { ...credentials, recaptcha: await recaptchaToken(siteKey) } : credentials);

  if (classic) return <ClassicLogin signIn={signIn} captcha={!!siteKey} onBack={profiles?.length ? () => setClassic(false) : null} />;
  if (picked) return <Unlock profile={picked} signIn={signIn} captcha={!!siteKey} onBack={() => setPicked(null)} />;

  return (
    <Backdrop>
      <div className="w-full max-w-3xl text-center">
        <img src="/logo.png" alt="Watchtower" className="mx-auto h-8 w-auto" />
        <h1 className="mt-10 font-display text-4xl sm:text-5xl">Who's watching?</h1>
        {profiles === null ? (
          <p className="mt-10 text-neutral-500">Loading…</p>
        ) : (
          <ul className="mt-10 flex flex-wrap justify-center gap-5 sm:gap-8">
            {profiles.map((p) => (
              <li key={p.id}>
                <button
                  onClick={() => setPicked(p)}
                  className="group flex w-24 flex-col items-center gap-3 outline-none sm:w-32"
                >
                  <span className="relative block rounded-lg ring-white transition-shadow duration-150 group-hover:ring-4 group-focus-visible:ring-4">
                    <Avatar avatar={p.avatar} name={p.name} id={p.id} className="h-24 w-24 sm:h-32 sm:w-32" rounded="rounded-lg" text="text-4xl sm:text-5xl" />
                    {p.unlock === 'pin' && (
                      <Lock size={14} className="absolute bottom-1.5 right-1.5 text-white/80 drop-shadow" aria-label="PIN" />
                    )}
                  </span>
                  <span className="w-full truncate text-sm text-neutral-400 transition-colors duration-150 group-hover:text-white sm:text-base">{p.name}</span>
                </button>
              </li>
            ))}
          </ul>
        )}
        <button onClick={() => setClassic(true)} className="mt-12 text-sm text-neutral-500 hover:text-neutral-300">
          Sign in with username
        </button>
        {siteKey && <CaptchaNotice />}
      </div>
    </Backdrop>
  );
}

/** Google's terms ask for this notice when the badge is hidden. */
function CaptchaNotice() {
  return (
    <p className="mt-8 text-center text-[11px] leading-relaxed text-neutral-600">
      Protected by reCAPTCHA. Google's{' '}
      <a href="https://policies.google.com/privacy" target="_blank" rel="noreferrer" className="underline hover:text-neutral-400">Privacy Policy</a> and{' '}
      <a href="https://policies.google.com/terms" target="_blank" rel="noreferrer" className="underline hover:text-neutral-400">Terms of Service</a> apply.
    </p>
  );
}

function Unlock({ profile, signIn, captcha, onBack }) {
  const [usePassword, setUsePassword] = useState(profile.unlock !== 'pin');
  const [value, setValue] = useState('');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const ref = useRef(null);

  useEffect(() => ref.current?.focus(), [usePassword]);

  const submit = async (e) => {
    e.preventDefault();
    if (!value) return;
    setBusy(true);
    setError('');
    try {
      await signIn(usePassword ? { user_id: profile.id, password: value } : { user_id: profile.id, pin: value });
    } catch (err) {
      setError(err.message);
      setValue('');
      setBusy(false);
      // after 5 wrong PINs the PIN is locked for 12 h: offer the password
      if (!usePassword && (err.status === 401 || err.status === 429)) api.profiles().then((r) => {
        const me = r.profiles.find((p) => p.id === profile.id);
        if (me && me.unlock !== 'pin') setUsePassword(true);
      }, () => {});
    }
  };

  const pinMode = !usePassword;

  return (
    <Backdrop>
      <form onSubmit={submit} className="w-full max-w-xs text-center">
        <Avatar avatar={profile.avatar} name={profile.name} id={profile.id} className="mx-auto h-24 w-24" rounded="rounded-lg" text="text-4xl" />
        <h1 className="mt-4 font-display text-3xl">{profile.name}</h1>
        <p className="mt-1 text-sm text-neutral-400">{pinMode ? 'Enter your PIN' : 'Enter your password'}</p>

        {pinMode ? (
          <input
            ref={ref}
            type="password"
            inputMode="numeric"
            autoComplete="off"
            pattern="\d*"
            maxLength={6}
            aria-label="PIN"
            value={value}
            onChange={(e) => setValue(e.target.value.replace(/\D/g, ''))}
            className="mt-6 w-full rounded-md bg-neutral-900 py-3 text-center text-3xl tracking-[0.6em] outline-none ring-1 ring-white/10 focus:ring-white/40"
          />
        ) : (
          <PasswordInput
              ref={ref}
              autoComplete="current-password"
              aria-label="Password"
              value={value}
              onChange={(e) => setValue(e.target.value)}
              className={input}
              wrapperClassName="mt-6"
            />
        )}

        {error && <p className="mt-3 text-sm text-red-400">{error}</p>}
        <button
          disabled={busy || (pinMode ? value.length < 4 : !value)}
          className="mt-5 w-full rounded-md bg-accent py-2 font-medium transition-[filter,opacity] duration-150 hover:brightness-110 disabled:opacity-50"
        >
          {busy ? 'Signing in…' : 'Continue'}
        </button>

        <div className="mt-6 flex items-center justify-between text-sm text-neutral-500">
          <button type="button" onClick={onBack} className="inline-flex items-center gap-1 hover:text-neutral-300">
            <ArrowLeft size={14} /> Profiles
          </button>
          {profile.unlock === 'pin' && (
            <button
              type="button"
              onClick={() => {
                setUsePassword((u) => !u);
                setValue('');
                setError('');
              }}
              className="hover:text-neutral-300"
            >
              {usePassword ? 'Use PIN' : 'Use password'}
            </button>
          )}
        </div>
        {captcha && <CaptchaNotice />}
      </form>
    </Backdrop>
  );
}

function ClassicLogin({ signIn, captcha, onBack }) {
  const [username, setUsername] = useState('');
  const [password, setPassword] = useState('');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);

  const submit = async (e) => {
    e.preventDefault();
    setBusy(true);
    setError('');
    try {
      await signIn({ username, password });
    } catch (err) {
      setError(err.message);
      setBusy(false);
    }
  };

  return (
    <Backdrop>
      <form onSubmit={submit} className="w-full max-w-sm space-y-4">
        <h1 className="flex flex-col items-center gap-4">
          <img src="/icon-192.png" alt="" className="h-20 w-20" />
          <img src="/logo.png" alt="Watchtower" className="h-9 w-auto" />
        </h1>
        <div className="space-y-1">
          <label htmlFor="username" className="text-sm text-neutral-400">Username</label>
          <input id="username" autoComplete="username" autoFocus value={username} onChange={(e) => setUsername(e.target.value)} className={input} />
        </div>
        <div className="space-y-1">
          <label htmlFor="password" className="text-sm text-neutral-400">Password</label>
          <PasswordInput id="password" autoComplete="current-password" value={password} onChange={(e) => setPassword(e.target.value)} className={input} />
        </div>
        {error && <p className="text-sm text-red-400">{error}</p>}
        <button disabled={busy || !username || !password} className="w-full rounded-md bg-accent py-2 font-medium transition-[filter,opacity] duration-150 hover:brightness-110 disabled:opacity-50">
          {busy ? 'Signing in…' : 'Sign in'}
        </button>
        {onBack && (
          <button type="button" onClick={onBack} className="mx-auto flex items-center gap-1 text-sm text-neutral-500 hover:text-neutral-300">
            <ArrowLeft size={14} /> Profiles
          </button>
        )}
        {captcha && <CaptchaNotice />}
      </form>
    </Backdrop>
  );
}
