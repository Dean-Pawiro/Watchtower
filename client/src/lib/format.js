// Small display helpers shared by cards.

export const episodeLabel = (type, season, episode) =>
  type === 'tv' ? `S${season} · E${episode}` : type === 'anime' ? `Ep ${episode}` : '';

const dayFmt = new Intl.DateTimeFormat(undefined, { weekday: 'short' });
const dateFmt = new Intl.DateTimeFormat(undefined, { day: 'numeric', month: 'short' });
const timeFmt = new Intl.DateTimeFormat(undefined, { hour: '2-digit', minute: '2-digit' });

/** "Today 14:00", "Fri 14:00", "12 Dec" — exact times only for anime, whose schedule has them. */
export function airLabel(iso, withTime) {
  const d = new Date(iso);
  const days = Math.round((new Date(d).setHours(0, 0, 0, 0) - new Date().setHours(0, 0, 0, 0)) / 86400000);
  const time = withTime ? ` ${timeFmt.format(d)}` : '';
  if (days === 0) return `Today${time}`;
  if (days === 1) return `Tomorrow${time}`;
  if (days === -1) return 'Yesterday';
  if (days > 1 && days < 7) return `${dayFmt.format(d)}${time}`;
  return dateFmt.format(d);
}
