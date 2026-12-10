import { NavLink } from 'react-router';

const LINKS = [
  { to: '/asian', label: 'Overview', end: true },
  { to: '/asian/browse', label: 'Browse' },
  { to: '/asian/vivamax', label: 'Vivamax' },
];

/** Sub-tabs of the Asian tab. */
export default function AsianNav({ className = '' }) {
  return (
    <nav className={`inline-flex rounded-full bg-black/50 p-0.5 text-xs ring-1 ring-white/15 backdrop-blur ${className}`}>
      {LINKS.map((l) => (
        <NavLink
          key={l.to}
          to={l.to}
          end={l.end}
          className={({ isActive }) =>
            `rounded-full px-3 py-1 font-medium transition ${isActive ? 'bg-white text-black' : 'text-neutral-300 hover:text-white'}`
          }
        >
          {l.label}
        </NavLink>
      ))}
    </nav>
  );
}
