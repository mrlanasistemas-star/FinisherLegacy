/**
 * Motion kit shared by the public site (ported from the Dasti project's
 * useGsap): GSAP + ScrollTrigger are loaded lazily, once, so they never
 * land in the entry chunk nor run during SSR. Every helper is a no-op on
 * the server and under prefers-reduced-motion.
 */
import type { gsap as GsapType } from 'gsap';
import type { ScrollTrigger as ScrollTriggerType } from 'gsap/ScrollTrigger';

export type GsapKit = {
    gsap: typeof GsapType;
    ScrollTrigger: typeof ScrollTriggerType;
};

let loader: Promise<GsapKit> | null = null;

export function loadGsap(): Promise<GsapKit> {
    loader ??= Promise.all([import('gsap'), import('gsap/ScrollTrigger')]).then(
        ([g, st]) => {
            const gsap = g.gsap;
            const ScrollTrigger = st.ScrollTrigger;
            gsap.registerPlugin(ScrollTrigger);
            // Phones: the URL bar showing/hiding must not re-layout triggers.
            ScrollTrigger.config({ ignoreMobileResize: true });
            gsap.defaults({ ease: 'power3.out', duration: 0.6 });

            return { gsap, ScrollTrigger };
        },
    );

    return loader;
}

export function isBrowser(): boolean {
    return typeof window !== 'undefined' && typeof document !== 'undefined';
}

export function prefersReducedMotion(): boolean {
    return (
        isBrowser() &&
        typeof window.matchMedia === 'function' &&
        window.matchMedia('(prefers-reduced-motion: reduce)').matches
    );
}

/** ≥1024px with a fine pointer: where smooth scroll and magnetism run. */
export function isDesktopPointer(): boolean {
    return (
        isBrowser() &&
        typeof window.matchMedia === 'function' &&
        window.matchMedia('(min-width: 1024px) and (pointer: fine)').matches
    );
}
