import { NavLink } from 'react-router';

const LINKS = [
  { to: '/asian', label: 'Overview', end: true },
  { to: '/asian/browse', label: 'Browse' },
  { to: '/asian/vivamax', label: 'Vivamax' },
];

/** Sub-tabs of the Asian tab. */
export default function AsianNav({ className = '' }) {
  return (
    <nav className={`inline-flex rounded-lg bg-black/50 p-0.5 text-xs ring-1 ring-white/10 backdrop-blur ${className}`}>
      {LINKS.map((l) => (
        <NavLink
          key={l.to}
          to={l.to}
          end={l.end}
          className={({ isActive }) =>
            `rounded-md px-3 py-1 font-medium transition-colors duration-150 ${isActive ? 'bg-white text-black' : 'text-neutral-300 hover:text-white'}`
          }
        >
          {l.label}
        </NavLink>
      ))}
    </nav>
  );
}
