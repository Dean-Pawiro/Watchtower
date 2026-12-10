// Invisible reCAPTCHA v3 for sign-in. Google's script loads only on the login
// screens, and only when the server has a site key configured.

let loading = null;

function load(siteKey) {
  if (!loading) {
    loading = new Promise((resolve, reject) => {
      const s = document.createElement('script');
      s.src = `https://www.google.com/recaptcha/api.js?render=${encodeURIComponent(siteKey)}`;
      s.async = true;
      s.onload = () => window.grecaptcha.ready(resolve);
      s.onerror = () => {
        loading = null;
        reject(new Error('Could not load the security check. Check your connection and try again.'));
      };
      document.head.appendChild(s);
    });
  }
  return loading;
}

/** Starts loading early so the first sign-in isn't slowed down. */
export const preloadRecaptcha = (siteKey) => siteKey && load(siteKey).catch(() => {});

/** A fresh token for one sign-in (tokens last 2 minutes and work once). */
export async function recaptchaToken(siteKey) {
  await load(siteKey);
  return window.grecaptcha.execute(siteKey, { action: 'login' });
}
