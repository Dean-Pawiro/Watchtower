import { useEffect, useRef } from 'react';

const typing = (el) => el && (el.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(el.tagName));

/**
 * Single-key shortcuts for the page: { f: fn, n: fn, ArrowLeft: fn }.
 * Ignored while typing in a field or with Ctrl/Alt/Meta held. Keys only reach us
 * while focus is on our page, not inside an embedded player frame.
 */
export function useHotkeys(map, enabled = true) {
  const ref = useRef(map);
  ref.current = map;
  useEffect(() => {
    if (!enabled) return undefined;
    const onKey = (e) => {
      if (e.ctrlKey || e.altKey || e.metaKey || typing(e.target)) return;
      const fn = ref.current[e.key] ?? ref.current[e.key.toLowerCase()];
      if (fn && fn(e) !== false) e.preventDefault();
    };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [enabled]);
}
