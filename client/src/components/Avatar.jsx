import {
  Bird, Cat, Clapperboard, Crown, Dog, Fish, Flame, Gamepad2, Gem, Ghost, Leaf, Moon, Music, Panda,
  Popcorn, Rabbit, Rocket, Skull, Squirrel, Star, Sun, Sword, Turtle, User, Zap,
} from 'lucide-react';

/** The built-in pictures; keep the keys in step with AVATAR_ICONS in server/src/profiles.php. */
export const AVATAR_ICONS = {
  cat: Cat, dog: Dog, rabbit: Rabbit, bird: Bird, fish: Fish, squirrel: Squirrel, turtle: Turtle, panda: Panda,
  ghost: Ghost, skull: Skull, rocket: Rocket, star: Star, flame: Flame, crown: Crown, gem: Gem, zap: Zap,
  gamepad: Gamepad2, popcorn: Popcorn, clapperboard: Clapperboard, music: Music, sword: Sword, leaf: Leaf, moon: Moon, sun: Sun,
};

export const AVATAR_COLORS = ['#e50914', '#f97316', '#eab308', '#22c55e', '#14b8a6', '#0ea5e9', '#6366f1', '#a855f7', '#ec4899', '#64748b'];

/** Users without a chosen colour get a steady one from their id. */
const fallbackColor = (id) => AVATAR_COLORS[(Number(id) || 0) % AVATAR_COLORS.length];

/**
 * A user's picture: an uploaded photo, or an icon on a colour, or their initial.
 * `avatar` is what the server sends: { url } or { icon, color }.
 */
export default function Avatar({ avatar, name, id, className = 'h-10 w-10', rounded = 'rounded-md', text = 'text-lg' }) {
  if (avatar?.url) {
    return <img src={`/${avatar.url}`} alt="" draggable={false} className={`${className} ${rounded} object-cover`} />;
  }
  const Icon = AVATAR_ICONS[avatar?.icon];
  const initial = (name || '?').trim().charAt(0).toUpperCase();
  return (
    <span
      className={`${className} ${rounded} grid place-items-center overflow-hidden text-white`}
      style={{ backgroundColor: avatar?.color || fallbackColor(id) }}
    >
      {Icon ? (
        <Icon className="h-3/5 w-3/5" strokeWidth={1.75} />
      ) : (
        <span className={`${text} font-semibold leading-none`}>{initial || <User />}</span>
      )}
    </span>
  );
}
