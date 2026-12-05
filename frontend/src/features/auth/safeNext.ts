/**
 * Where to go after signing in. Only same-app paths are allowed, so a crafted
 * ?next=https://evil.example (or //evil.example) can't send users elsewhere.
 */
const AUTH_PATHS = [
  '/login',
  '/register',
  '/forgot-password',
  '/reset-password',
  '/verify-email',
  // Only right after a new Google account is created, never as a destination after a later login.
  '/complete-profile',
  '/logout',
];

export function safeNext(next: string | null | undefined, fallback = '/'): string {
  if (!next || !next.startsWith('/') || next.startsWith('//') || next.includes('\\')) {
    return fallback;
  }
  const path = next.split(/[?#]/)[0] ?? '';
  if (AUTH_PATHS.some((auth) => path === auth || path.startsWith(`${auth}/`))) return fallback;
  return next;
}
