import { useCallback, useEffect, useRef, useState } from 'react';
import { Link } from 'react-router';
import { ChevronLeft, ChevronRight, ExternalLink, Play } from 'lucide-react';
import Meta, { Rating } from './Meta.jsx';
import { STATUS_LABELS, TYPE_LABELS } from '../lib/labels.js';

const EVERY_MS = 8000;
const SWIPE_PX = 60; // how far a drag must go to change slide

/**
 * Full-width hero slider over the trending titles. Moves on every 8 s, pauses
 * while hovered or when the tab is hidden; arrows, dots, mouse drag and touch
 * swipe move by hand.
 * `toggle` is an optional node (the Movies/Series/Anime switch) drawn top-right.
 */
export default function HeroBanner({ heroes, toggle, loading }) {
  const [index, setIndex] = useState(0);
  const [paused, setPaused] = useState(false);
  const count = heroes.length;
  const [dx, setDx] = useState(0); // live drag offset in px
  const drag = useRef(null); // { x, y, id, moved }
  const suppressClick = useRef(false);

  useEffect(() => setIndex(0), [heroes]);

  const go = useCallback((d) => setIndex((i) => (i + d + count) % count), [count]);

  useEffect(() => {
    if (paused || count < 2) return undefined;
    const t = setInterval(() => {
      if (document.visibilityState === 'visible') go(1);
    }, EVERY_MS);
    return () => clearInterval(t);
  }, [paused, count, go, index]); // index: restart the timer after a manual move

  const onPointerDown = (e) => {
    if (count < 2 || (e.pointerType === 'mouse' && e.button !== 0)) return;
    drag.current = { x: e.clientX, y: e.clientY, id: e.pointerId, moved: false };
  };
  const onPointerMove = (e) => {
    const d = drag.current;
    if (!d || d.id !== e.pointerId) return;
    const mx = e.clientX - d.x;
    if (!d.moved) {
      // only a mostly-horizontal move is a drag; vertical lets the page scroll
      if (Math.abs(mx) < 8 || Math.abs(mx) < Math.abs(e.clientY - d.y)) return;
      d.moved = true;
      setPaused(true);
      e.currentTarget.setPointerCapture?.(e.pointerId);
    }
    setDx(mx);
  };
  const endDrag = (e) => {
    const d = drag.current;
    if (!d || d.id !== e.pointerId) return;
    drag.current = null;
    if (d.moved) {
      suppressClick.current = true; // the click that ends a drag is not a click on Play
      setTimeout(() => (suppressClick.current = false), 0);
      const mx = e.clientX - d.x;
      if (Math.abs(mx) >= SWIPE_PX) go(mx < 0 ? 1 : -1);
      if (e.pointerType !== 'mouse') setPaused(false);
    }
    setDx(0);
  };

  const hero = heroes[index];
  if (!hero) return null;

  const meta = [
    TYPE_LABELS[hero.type],
    hero.year,
    hero.runtime ? `${hero.runtime} min` : null,
    <Rating key="r" value={hero.rating} />,
  ];

  const arrow =
    'absolute top-1/2 z-10 hidden -translate-y-1/2 rounded-full bg-black/40 p-2 text-white opacity-0 backdrop-blur transition hover:bg-black/70 group-hover/hero:opacity-100 md:block';

  return (
    <section
      className={`group/hero relative h-[62vh] min-h-[420px] w-full touch-pan-y select-none overflow-hidden md:h-[72vh] ${
        count > 1 ? (dx ? 'cursor-grabbing' : 'cursor-grab') : ''
      }`}
      onMouseEnter={() => setPaused(true)}
      onMouseLeave={() => setPaused(false)}
      onPointerDown={onPointerDown}
      onPointerMove={onPointerMove}
      onPointerUp={endDrag}
      onPointerCancel={endDrag}
      onClickCapture={(e) => {
        if (suppressClick.current) {
          e.preventDefault();
          e.stopPropagation();
        }
      }}
      onDragStart={(e) => e.preventDefault()}
      aria-roledescription="carousel"
    >
      {heroes.map((h, i) => (
        <img
          key={`${h.type}-${h.id}`}
          src={h.backdrop}
          alt=""
          className={`absolute inset-0 h-full w-full object-cover transition-opacity duration-700 ${i === index ? 'opacity-100' : 'opacity-0'}`}
          style={i === index && dx ? { transform: `translateX(${dx * 0.25}px) scale(1.04)` } : undefined}
          loading={i === 0 ? 'eager' : 'lazy'}
          draggable={false}
        />
      ))}
      <div className="absolute inset-0 bg-gradient-to-r from-neutral-950 via-neutral-950/60 to-transparent" />
      <div className="absolute inset-0 bg-gradient-to-t from-neutral-950 via-transparent to-neutral-950/30" />

      {toggle && <div className="absolute right-4 top-4 z-20 sm:right-6">{toggle}</div>}

      {count > 1 && (
        <>
          <button aria-label="Previous" onClick={() => go(-1)} className={`${arrow} left-3`}>
            <ChevronLeft size={24} />
          </button>
          <button aria-label="Next" onClick={() => go(1)} className={`${arrow} right-3`}>
            <ChevronRight size={24} />
          </button>
        </>
      )}

      <div
        key={`${hero.type}-${hero.id}`}
        className={`relative mx-auto flex h-full max-w-7xl animate-[fadeIn_.6s_ease] flex-col justify-end gap-4 px-4 pb-16 sm:px-6 md:pb-24 ${loading ? 'opacity-50' : ''}`}
        style={dx ? { transform: `translateX(${dx}px)`, opacity: Math.max(0.3, 1 - Math.abs(dx) / 500) } : undefined}
      >
        <p className="text-xs font-semibold uppercase tracking-[0.2em] text-accent">
          #{index + 1} Trending today
        </p>
        <h1 className="max-w-2xl text-4xl font-bold tracking-tight md:text-6xl">{hero.title}</h1>
        <Meta className="text-sm text-neutral-300" items={[...meta, hero.genres?.slice(0, 3).join(', ')]} />
        <p className="line-clamp-3 max-w-xl text-neutral-200">{hero.overview}</p>
        <div className="flex flex-wrap items-center gap-3 pt-1">
          <Link to={`/watch/${hero.type}/${hero.id}`} className="inline-flex items-center gap-2 rounded-md bg-white px-5 py-2.5 font-semibold text-black hover:bg-neutral-200">
            <Play size={18} className="fill-current" /> Play
          </Link>
          <Link to={`/title/${hero.type}/${hero.id}`} className="rounded-md bg-white/15 px-5 py-2.5 font-semibold backdrop-blur hover:bg-white/25">
            More info
          </Link>
          {hero.trailer_youtube && (
            <a
              href={`https://www.youtube.com/watch?v=${encodeURIComponent(hero.trailer_youtube)}`}
              target="_blank"
              rel="noopener noreferrer"
              className="inline-flex items-center gap-1.5 px-2 py-2.5 text-sm text-neutral-300 hover:text-white"
            >
              Trailer <ExternalLink size={14} />
            </a>
          )}
          {hero.status && (
            <span className="rounded bg-accent/90 px-2 py-1 text-xs font-semibold uppercase tracking-wide">{STATUS_LABELS[hero.status]}</span>
          )}
        </div>
      </div>

      {count > 1 && (
        <div className="absolute bottom-16 right-4 z-10 flex gap-1.5 sm:right-6 md:bottom-24">
          {heroes.map((h, i) => (
            <button
              key={`${h.type}-${h.id}`}
              onClick={() => setIndex(i)}
              aria-label={`Show ${h.title}`}
              aria-current={i === index ? 'true' : undefined}
              className={`h-1.5 rounded-full transition-all ${i === index ? 'w-6 bg-white' : 'w-1.5 bg-white/40 hover:bg-white/70'}`}
            />
          ))}
        </div>
      )}
    </section>
  );
}
