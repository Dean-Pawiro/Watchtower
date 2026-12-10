import { useState } from 'react';
import { Eye, EyeOff } from 'lucide-react';

/**
 * A password field with an eye button that shows or hides what was typed.
 * Takes every <input> prop (value, onChange, autoComplete, ref, ...); `className`
 * styles the input, `wrapperClassName` the box around it (margins, width).
 */
export default function PasswordInput({ className = '', wrapperClassName = '', ...props }) {
  const [shown, setShown] = useState(false);
  return (
    <div className={`relative ${wrapperClassName}`}>
      <input {...props} type={shown ? 'text' : 'password'} className={`${className} w-full pr-10`} />
      <button
        type="button"
        onClick={() => setShown((s) => !s)}
        aria-label={shown ? 'Hide password' : 'Show password'}
        aria-pressed={shown}
        title={shown ? 'Hide password' : 'Show password'}
        className="absolute inset-y-0 right-0 flex w-10 items-center justify-center text-neutral-500 hover:text-neutral-200 focus-visible:text-white focus-visible:outline-none"
      >
        {shown ? <EyeOff size={17} /> : <Eye size={17} />}
      </button>
    </div>
  );
}
