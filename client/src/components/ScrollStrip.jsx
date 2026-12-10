import { useCallback, useEffect, useRef, useState } from 'react';
import { ChevronLeft, ChevronRight } from 'lucide-react';

/**
 * A one-line strip of buttons that scrolls sideways: arrow buttons at whichever end
 * has more, the mouse wheel scrolls it, and it can be dragged with the mouse.
 * `activeKey` changing scrolls the element marked data-active into view.
 */
export default function ScrollStrip({ children, activeKey, className = '' }) {
  const ref = useRef(null);
  const drag = useRef(null);
  const [edges, setEdges] = useState({ left: false, right: false });

  const measure = useCallback(() => {
    const el = ref.current;
    if (!el) return;
    setEdges({ left: el.scrollLeft > 2, right: el.scrollLeft + el.clientWidth < el.scrollWidth - 2 });
  }, []);

  useEffect(() => {
    const el = ref.current;
    if (!el) return undefined;
    measure();
    const ro = new ResizeObserver(measure);
    ro.observe(el);
    // Vertical wheel scrolls the strip sideways, but only while it can still move.
    const onWheel = (e) => {
      if (Math.abs(e.deltaY) <= Math.abs(e.deltaX) || el.scrollWidth <= el.clientWidth) return;
      const atStart = el.scrollLeft <= 0 && e.deltaY < 0;
      const atEnd = el.scrollLeft + el.clientWidth >= el.scrollWidth - 1 && e.deltaY > 0;
      if (atStart || atEnd) return;
      e.preventDefault();
      el.scrollLeft += e.deltaY;
    };
    el.addEventListener('wheel', onWheel, { passive: false });
    return () => {
      ro.disconnect();
      el.removeEventListener('wheel', onWheel);
    };
  }, [measure]);

  useEffect(() => {
    const active = ref.current?.querySelector('[data-active="true"]');
    active?.scrollIntoView({ block: 'nearest', inline: 'nearest', behavior: 'smooth' });
  }, [activeKey]);

  const scroll = (dir) => {
    const el = ref.current;
    if (el) el.scrollBy({ left: dir * el.clientWidth * 0.8, behavior: 'smooth' });
  };

  // Mouse drag; touch and pens already scroll natively.
  const onPointerDown = (e) => {
    if (e.pointerType !== 'mouse' || e.button !== 0) return;
    drag.current = { x: e.clientX, left: ref.current.scrollLeft, moved: false };
  };
  const onPointerMove = (e) => {
    const d = drag.current;
    if (!d) return;
    const dx = e.clientX - d.x;
    if (!d.moved && Math.abs(dx) < 5) return;
    if (!d.moved) ref.current.setPointerCapture(e.pointerId);
    d.moved = true;
    ref.current.scrollLeft = d.left - dx;
  };
  const endDrag = (e) => {
    const d = drag.current;
    drag.current = null;
    if (d?.moved && ref.current.hasPointerCapture?.(e.pointerId)) ref.current.releasePointerCapture(e.pointerId);
    // a drag shouldn't also count as a click on the button it ended on
    if (d?.moved) {
      const stop = (ev) => { ev.stopPropagation(); ev.preventDefault(); };
      window.addEventListener('click', stop, { capture: true, once: true });
      setTimeout(() => window.removeEventListener('click', stop, { capture: true }), 0);
    }
  };

  const arrow = 'absolute top-1/2 z-10 hidden h-8 w-8 -translate-y-1/2 place-items-center rounded-full bg-neutral-800 text-white shadow-lg ring-1 ring-white/15 hover:bg-neutral-700 sm:grid';

  return (
    <div className={`relative ${className}`}>
      {edges.left && (
        <>
          <div className="pointer-events-none absolute inset-y-0 left-0 z-[5] w-12 bg-gradient-to-r from-neutral-950 to-transparent" />
          <button type="button" aria-label="Scroll left" onClick={() => scroll(-1)} className={`${arrow} left-0`}>
            <ChevronLeft size={18} />
          </button>
        </>
      )}
      <div
        ref={ref}
        onScroll={measure}
        onPointerDown={onPointerDown}
        onPointerMove={onPointerMove}
        onPointerUp={endDrag}
        onPointerCancel={endDrag}
        onDragStart={(e) => e.preventDefault()}
        className="scrollbar-none flex select-none gap-2 overflow-x-auto px-1 py-1"
      >
        {children}
      </div>
      {edges.right && (
        <>
          <div className="pointer-events-none absolute inset-y-0 right-0 z-[5] w-12 bg-gradient-to-l from-neutral-950 to-transparent" />
          <button type="button" aria-label="Scroll right" onClick={() => scroll(1)} className={`${arrow} right-0`}>
            <ChevronRight size={18} />
          </button>
        </>
      )}
    </div>
  );
}
