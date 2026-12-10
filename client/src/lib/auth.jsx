import { createContext, useCallback, useContext, useEffect, useState } from 'react';
import { api, setUnauthorizedHandler } from './api.js';

const AuthContext = createContext(null);

export function AuthProvider({ children }) {
  const [user, setUser] = useState(undefined); // undefined = still checking

  useEffect(() => {
    setUnauthorizedHandler(() => setUser(null));
    api.me().then((r) => setUser(r.user), () => setUser(null));
  }, []);

  // credentials: { user_id, pin } | { user_id, password } | { username, password }
  const login = useCallback(async (credentials) => {
    const r = await api.login(credentials);
    // The sign-in only sticks if the browser keeps our session cookie. Some block it
    // (cookie settings, privacy extensions); without this check they got a black page.
    const check = await api.me().catch(() => null);
    if (!check?.user) {
      throw new Error(
        'Your browser didn\'t keep the sign-in. Allow cookies for this site (the icon left of the address, then Cookies and site data), turn off ad or privacy blockers for it, and try again.',
      );
    }
    setUser(r.user);
  }, []);

  const logout = useCallback(async () => {
    await api.logout().catch(() => {});
    setUser(null);
  }, []);

  // after editing your own profile
  const updateUser = useCallback((u) => setUser(u), []);

  return <AuthContext.Provider value={{ user, login, logout, updateUser }}>{children}</AuthContext.Provider>;
}

export const useAuth = () => useContext(AuthContext);
