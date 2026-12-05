import { useEffect, useRef } from 'react';
import { useSearchParams } from 'react-router';
import { PageLoader } from '@/app/routes/PageLoader';
import { useAuth } from '@/lib/auth/useAuth';
import { goTo } from '@/lib/browser';

/** Only a public-site path like /en/ or /fr/features: never another site. */
export function safePublicPath(value: string | null): string {
  if (!value || !/^\/(en|fr|es)(\/[A-Za-z0-9/_-]*)?$/.test(value)) return '/en/';
  return value;
}

/**
 * /app/logout?to=/en/: the public site's "Log out" (its account menu can't
 * call the API itself). Ends the session, which also clears the session hint
 * cookie, then returns to the page the visitor came from.
 */
export function LogoutPage() {
  const { status, signOut } = useAuth();
  const [params] = useSearchParams();
  const destination = safePublicPath(params.get('to'));
  const started = useRef(false);

  useEffect(() => {
    if (status === 'loading' || started.current) return;
    started.current = true;
    if (status === 'authenticated') void signOut().finally(() => goTo(destination));
    else goTo(destination);
  }, [status, signOut, destination]);

  return <PageLoader />;
}
