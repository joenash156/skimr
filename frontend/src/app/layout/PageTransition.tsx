import { LazyMotion, MotionConfig, domAnimation, m } from 'motion/react';
import { useLocation, useOutlet } from 'react-router';

/** A project's tabs share one key, so its header stays put when switching tabs. */
export function pageKey(pathname: string): string {
  return pathname.match(/^\/projects\/[^/]+/)?.[0] ?? pathname;
}

/**
 * The main pane fades up when the page changes (Framer Motion, `motion`).
 * Only the page content moves: the sidebar and top bar stay still.
 * LazyMotion with the small domAnimation feature set keeps the bundle light;
 * MotionConfig follows the visitor's reduced-motion setting.
 */
export function PageTransition() {
  const { pathname } = useLocation();
  const outlet = useOutlet();
  return (
    <LazyMotion features={domAnimation} strict>
      <MotionConfig reducedMotion="user">
        <m.div
          key={pageKey(pathname)}
          initial={{ opacity: 0, y: 12 }}
          animate={{ opacity: 1, y: 0 }}
          transition={{ duration: 0.32, ease: [0.16, 1, 0.3, 1] }}
        >
          {outlet}
        </m.div>
      </MotionConfig>
    </LazyMotion>
  );
}
