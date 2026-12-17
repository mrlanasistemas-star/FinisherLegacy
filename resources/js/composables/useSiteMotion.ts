/**
 * Site-wide motion for the PUBLIC shell (mounted once in PublicLayout;
 * ported from the Dasti project's useSiteMotion, adapted to Inertia):
 *
 * - Smooth scrolling (Lenis) — desktop with a fine pointer only. Phones
 *   keep native scrolling. Paused while a dialog/sheet locks the body and
 *   never applied inside dialogs, 3D viewers or maps.
 * - Magnetic CTAs — `.fl-btn-primary`, `.fl-btn-secondary` and any
 *   `[data-magnetic]` lean a few px toward the cursor (desktop only). Uses
 *   the `translate` property so it composes with hover transforms.
 * - Scroll parallax — any `[data-parallax]` inside <main> drifts gently
 *   while it crosses the viewport (value = amplitude in %, default 5).
 *   Drives the `--fl-py` custom property (CSS: `translate`), so it never
 *   fights v-reveal's transform.
 *
 * Nothing runs on the server, in the back office (different layout) or
 * under prefers-reduced-motion. GSAP/Lenis are lazy chunks.
 */
import { router } from '@inertiajs/vue3';
import { onBeforeUnmount, onMounted } from 'vue';
import { isDesktopPointer, loadGsap, prefersReducedMotion } from '@/lib/motion';

type LenisLike = {
    raf(time: number): void;
    resize(): void;
    stop(): void;
    start(): void;
    destroy(): void;
    scrollTo(target: number | HTMLElement, options?: object): void;
    on(event: 'scroll', cb: () => void): void;
};

let activeLenis: LenisLike | null = null;

/** Programmatic scroll that cooperates with Lenis when it is active. */
export function smoothScrollTo(target: number | HTMLElement, offset = 0) {
    if (activeLenis && !prefersReducedMotion()) {
        activeLenis.scrollTo(target, { offset: -offset, duration: 1.1 });

        return;
    }

    const top =
        typeof target === 'number'
            ? target
            : target.getBoundingClientRect().top + window.scrollY - offset;
    window.scrollTo({
        top,
        behavior: prefersReducedMotion() ? 'auto' : 'smooth',
    });
}

/** Nodes whose wheel/touch must stay native (scrollable overlays, 3D, maps). */
const PREVENT_SELECTOR = [
    '[role="dialog"]',
    '[role="listbox"]',
    '[role="menu"]',
    '[data-lenis-prevent]',
    '[data-reka-popper-content-wrapper]',
    'model-viewer',
    'canvas',
    '.leaflet-container',
].join(',');

const MAGNETIC_SELECTOR = '.fl-btn-primary, .fl-btn-secondary, [data-magnetic]';

export function useSiteMotion() {
    let lenis: LenisLike | null = null;
    let ctx: { revert(): void } | null = null;
    let lockObserver: MutationObserver | null = null;
    let disposed = false;
    let pageTimer = 0;
    const offs: (() => void)[] = [];

    async function setupLenis() {
        if (lenis || prefersReducedMotion() || !isDesktopPointer()) {
            return;
        }

        const [{ default: Lenis }, { gsap, ScrollTrigger }] = await Promise.all(
            [import('lenis'), loadGsap(), import('lenis/dist/lenis.css')],
        );

        if (disposed || lenis) {
            return;
        }

        const instance = new Lenis({
            lerp: 0.12,
            wheelMultiplier: 0.95,
            allowNestedScroll: true,
            stopInertiaOnNavigate: true,
            prevent: (node: HTMLElement) => !!node.closest?.(PREVENT_SELECTOR),
        }) as unknown as LenisLike;

        instance.on('scroll', ScrollTrigger.update);
        const tick = (time: number) => instance.raf(time * 1000);
        gsap.ticker.add(tick);
        gsap.ticker.lagSmoothing(0);

        // A dialog/sheet (reka-ui) locks the page with overflow:hidden on
        // <body>: pause Lenis so the wheel cannot scroll the page behind it.
        const syncLock = () => {
            const locked =
                document.body.style.overflow === 'hidden' ||
                document.documentElement.style.overflow === 'hidden';

            if (locked) {
                instance.stop();
            } else {
                instance.start();
            }
        };
        lockObserver = new MutationObserver(syncLock);
        lockObserver.observe(document.body, {
            attributes: true,
            attributeFilter: ['style'],
        });

        lenis = instance;
        activeLenis = instance;
        offs.push(() => {
            lockObserver?.disconnect();
            lockObserver = null;
            gsap.ticker.remove(tick);
            gsap.ticker.lagSmoothing(500, 33);
            instance.destroy();
            lenis = null;
            activeLenis = null;
        });
    }

    async function setupPage() {
        ctx?.revert();
        ctx = null;

        if (prefersReducedMotion()) {
            return;
        }

        const main = document.getElementById('contenido');
        const targets = main
            ? Array.from(main.querySelectorAll<HTMLElement>('[data-parallax]'))
            : [];

        if (!targets.length) {
            lenis?.resize();

            return;
        }

        const { gsap, ScrollTrigger } = await loadGsap();

        if (disposed || !main) {
            return;
        }

        const desktop = isDesktopPointer();
        ctx = gsap.context(() => {
            targets.forEach((el) => {
                const amp =
                    (Number(el.dataset.parallax) || 5) * (desktop ? 1 : 0.6);
                el.classList.add('has-parallax');
                gsap.fromTo(
                    el,
                    { '--fl-py': `${-amp}%` },
                    {
                        '--fl-py': `${amp}%`,
                        ease: 'none',
                        scrollTrigger: {
                            trigger: el.parentElement ?? el,
                            start: 'top bottom',
                            end: 'bottom top',
                            scrub: desktop ? true : 0.4,
                        },
                    },
                );
            });
        }, main);
        ScrollTrigger.refresh();
        lenis?.resize();
    }

    function onPointerMove(event: PointerEvent) {
        if (event.pointerType !== 'mouse') {
            return;
        }

        const target = event.target as HTMLElement | null;
        const btn = target?.closest?.<HTMLElement>(MAGNETIC_SELECTOR);

        if (!btn || btn.closest('[data-no-magnetic]')) {
            return;
        }

        const rect = btn.getBoundingClientRect();
        const x = (event.clientX - rect.left - rect.width / 2) * 0.16;
        const y = (event.clientY - rect.top - rect.height / 2) * 0.28;
        btn.dataset.mag = '1';
        btn.style.translate = `${x.toFixed(1)}px ${y.toFixed(1)}px`;
    }

    function onPointerOut(event: PointerEvent) {
        const target = event.target as HTMLElement | null;
        const btn = target?.closest?.<HTMLElement>('[data-mag]');

        if (!btn || btn.contains(event.relatedTarget as Node | null)) {
            return;
        }

        btn.style.translate = '';
    }

    function schedulePage(delay = 520) {
        window.clearTimeout(pageTimer);
        pageTimer = window.setTimeout(() => void setupPage(), delay);
    }

    onMounted(() => {
        if (prefersReducedMotion()) {
            return;
        }

        void setupLenis();

        if (isDesktopPointer()) {
            document.addEventListener('pointermove', onPointerMove, {
                passive: true,
            });
            document.addEventListener('pointerout', onPointerOut, {
                passive: true,
            });
        }

        schedulePage(700);

        // Each Inertia page: re-sync Lenis with the scroll position Inertia
        // set (top or restored) and rebuild the parallax triggers.
        offs.push(
            router.on('navigate', () => {
                requestAnimationFrame(() =>
                    requestAnimationFrame(() => {
                        lenis?.resize();
                        lenis?.scrollTo(window.scrollY, {
                            immediate: true,
                            force: true,
                        });
                    }),
                );
                schedulePage();
            }),
        );
    });

    onBeforeUnmount(() => {
        disposed = true;
        window.clearTimeout(pageTimer);
        ctx?.revert();
        ctx = null;
        offs.splice(0).forEach((off) => off());
        document.removeEventListener('pointermove', onPointerMove);
        document.removeEventListener('pointerout', onPointerOut);
    });
}
