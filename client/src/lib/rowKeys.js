// Arrow keys on the homescreen: left/right move between cards in a row,
// up/down jump to the row above/below. Only active once a card has focus
// (Tab or a click), so the page still scrolls normally otherwise.

const cardLink = (el) => (el.matches('a, button') ? el : el.querySelector('a'));

function move(e, dx, dy) {
  const active = document.activeElement;
  const row = active?.closest('[data-row]');
  if (!row) return false;
  const cards = [...row.children];
  const index = cards.findIndex((c) => c.contains(active));
  let target;
  if (dx) {
    target = cards[index + dx];
  } else {
    const rows = [...document.querySelectorAll('[data-row]')];
    const next = rows[rows.indexOf(row) + dy];
    if (!next) return false;
    const list = [...next.children];
    target = list[Math.min(index, list.length - 1)];
  }
  const link = target && cardLink(target);
  if (!link) return false;
  link.focus({ preventScroll: true });
  link.scrollIntoView({ block: 'nearest', inline: 'nearest', behavior: 'smooth' });
  return true;
}

export const rowKeys = {
  ArrowRight: (e) => move(e, 1, 0),
  ArrowLeft: (e) => move(e, -1, 0),
  ArrowDown: (e) => move(e, 0, 1),
  ArrowUp: (e) => move(e, 0, -1),
};
