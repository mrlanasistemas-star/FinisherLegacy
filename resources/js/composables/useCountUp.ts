/**
 * `v-count-up` — the number inside an element counts up from 0 the first
 * time it scrolls into view ("42.2 km", "1,250", "98%" — the first number
 * in the text is animated, the rest of the text is kept as is).
 *
 *   <span v-count-up>42.2 km</span>
 *   <span v-count-up="{ duration: 900 }">{{ total }}</span>
 *
 * Content safety: SSR / first paint renders the real value. The directive
 * only animates elements that are BELOW the viewport when mounted (so a
 * visible number never flashes to 0) and does nothing under
 * prefers-reduced-motion. If the bound text changes later, Vue re-renders
 * it and the directive leaves it alone.
 */
import type { Directive, DirectiveBinding } from 'vue';
import { prefersReducedMotion } from '@/lib/motion';

type CountUpOptions = { duration?: number };

const NUMBER = /\d[\d,]*(?:\.\d+)?/;
const observers = new WeakMap<HTMLElement, IntersectionObserver>();

function easeOutCubic(t: number) {
    return 1 - Math.pow(1 - t, 3);
}

type Parsed = {
    original: string;
    target: number;
    format: (value: number) => string;
};

function parse(original: string): Parsed | null {
    const match = NUMBER.exec(original);

    if (!match) {
        return null;
    }

    const raw = match[0];
    const target = Number(raw.replace(/,/g, ''));

    if (!Number.isFinite(target) || target === 0) {
        return null;
    }

    const decimals = raw.includes('.') ? raw.split('.')[1].length : 0;
    const grouped = raw.includes(',');
    const before = original.slice(0, match.index);
    const after = original.slice(match.index + raw.length);
    const format = (value: number) =>
        `${before}${value.toLocaleString('en-US', {
            minimumFractionDigits: decimals,
            maximumFractionDigits: decimals,
            useGrouping: grouped,
        })}${after}`;

    return { original, target, format };
}

function animate(el: HTMLElement, parsed: Parsed, duration: number) {
    // Vue re-rendered the text meanwhile: that value wins, no animation.
    if (el.textContent !== parsed.format(0)) {
        el.style.minWidth = '';

        return;
    }

    const { original, target, format } = parsed;

    const start = performance.now();
    const frame = (now: number) => {
        const progress = Math.min(1, (now - start) / duration);
        el.textContent = format(target * easeOutCubic(progress));

        if (progress < 1) {
            requestAnimationFrame(frame);
        } else {
            el.textContent = original;
            el.style.minWidth = '';
        }
    };
    requestAnimationFrame(frame);
}

function mounted(
    el: HTMLElement,
    binding: DirectiveBinding<CountUpOptions | undefined>,
) {
    if (prefersReducedMotion() || typeof IntersectionObserver === 'undefined') {
        return;
    }

    // Already on screen: show the real value, no flash.
    if (el.getBoundingClientRect().top < window.innerHeight) {
        return;
    }

    const parsed = parse(el.textContent ?? '');

    if (!parsed) {
        return;
    }

    // Off screen: park it at 0 so it never flashes the final value first,
    // reserving the final width so the counting never shifts the layout.
    if (getComputedStyle(el).display === 'inline') {
        el.style.display = 'inline-block';
    }

    el.style.minWidth = `${el.getBoundingClientRect().width}px`;
    el.textContent = parsed.format(0);
    const duration = binding.value?.duration ?? 1100;
    const observer = new IntersectionObserver(
        (entries) => {
            if (entries.some((entry) => entry.isIntersecting)) {
                observer.disconnect();
                observers.delete(el);
                animate(el, parsed, duration);
            }
        },
        { threshold: 0.4 },
    );
    observer.observe(el);
    observers.set(el, observer);
}

export const vCountUp: Directive<HTMLElement, CountUpOptions | undefined> = {
    mounted,
    unmounted(el) {
        observers.get(el)?.disconnect();
        observers.delete(el);
    },
    getSSRProps: () => ({}),
};
