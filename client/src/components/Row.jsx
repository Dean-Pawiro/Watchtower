import { useRef } from 'react';
import { ChevronLeft, ChevronRight } from 'lucide-react';

/** A titled horizontal carousel with scroll buttons on wider screens. */
export default function Row({ title, children }) {
  const ref = useRef(null);
  const scroll = (dir) => {
    const el = ref.current;
    if (el) el.scrollBy({ left: dir * el.clientWidth * 0.9, behavior: 'smooth' });
  };

  const arrow =
    'absolute top-0 z-10 hidden h-full w-10 items-center justify-center bg-neutral-950/70 text-2xl text-white opacity-0 transition group-hover/row:opacity-100 hover:bg-neutral-950/90 md:flex';

  return (
    <section className="group/row">
      {typeof title === 'string' ? (
        <h2 className="mb-3 px-4 text-lg font-semibold sm:px-6 md:text-xl">{title}</h2>
      ) : (
        <div className="mb-3 px-4 sm:px-6">{title}</div>
      )}
      <div className="relative">
        <button aria-label="Scroll left" onClick={() => scroll(-1)} className={`${arrow} left-0`}>
          <ChevronLeft size={28} />
        </button>
        <div ref={ref} data-row className="scrollbar-none flex snap-x gap-3 overflow-x-auto scroll-px-4 px-4 pb-2 sm:scroll-px-6 sm:px-6 md:gap-4">
          {children}
        </div>
        <button aria-label="Scroll right" onClick={() => scroll(1)} className={`${arrow} right-0`}>
          <ChevronRight size={28} />
        </button>
      </div>
    </section>
  );
}
