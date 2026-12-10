import { NavLink } from 'react-router';
import { SlidersHorizontal, Users } from 'lucide-react';
import { useAuth } from '../lib/auth.jsx';

/** General / Users tabs at the top of Settings. Users is for admins only. */
export default function SettingsTabs() {
  const { user } = useAuth();
  const tabs = [{ to: '/settings', label: 'General', icon: SlidersHorizontal, end: true }];
  if (user.is_admin) tabs.push({ to: '/settings/users', label: 'Users', icon: Users });
  if (tabs.length < 2) return null;
  return (
    <nav className="flex gap-1 border-b border-white/10">
      {tabs.map(({ to, label, icon: Icon, end }) => (
        <NavLink
          key={to}
          to={to}
          end={end}
          className={({ isActive }) =>
            `-mb-px inline-flex items-center gap-1.5 border-b-2 px-3 py-2 text-sm ${
              isActive ? 'border-accent text-white' : 'border-transparent text-neutral-400 hover:text-neutral-200'
            }`
          }
        >
          <Icon size={15} /> {label}
        </NavLink>
      ))}
    </nav>
  );
}
