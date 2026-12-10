import { external } from './external.js';

// Player sources live in ./sources/, one file per source plus order.js. That folder
// is kept out of git (see sources/README.md), so the public repository names no
// sources; without it the app still builds and offers only "Where to watch".
const modules = import.meta.glob('./sources/*.js', { eager: true });

const ADAPTERS = { external };
let order = {};
for (const mod of Object.values(modules)) {
  if (mod.order) order = mod.order;
  for (const value of Object.values(mod)) {
    if (value && typeof value === 'object' && typeof value.id === 'string' && typeof value.getSource === 'function') {
      ADAPTERS[value.id] = value;
    }
  }
}

// Player order per media type: Auto starts at the first one that supports the
// title and moves down the list when a player reports it can't play. Set in
// sources/order.js; without it, every source in file-name order.
const all = Object.keys(ADAPTERS).filter((id) => id !== 'external');
export const config = {
  players: {
    movie: order.movie || all,
    tv: order.tv || all,
    anime: order.anime || all,
  },
};

/** Every embedded player that can play this title, in Auto's order. */
export function playersFor(media) {
  return (config.players[media.type] || []).map((id) => ADAPTERS[id]).filter((a) => a?.supports(media));
}

export function playerById(id) {
  return ADAPTERS[id] || null;
}

export function pickPlayer(media, preferred) {
  if (preferred && ADAPTERS[preferred]?.supports(media)) return ADAPTERS[preferred];
  return playersFor(media)[0] || null;
}

/** The last resort: open the title somewhere else. */
export const fallbackPlayer = external;
