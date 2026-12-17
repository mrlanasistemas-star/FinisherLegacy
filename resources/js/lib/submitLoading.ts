/**
 * Submit-button loading state for EVERY Inertia form (public site and back
 * office) without touching each page: the button that submitted a form
 * gets `data-fl-loading` (spinner via CSS, label kept for width, pointer
 * events off) while the Inertia visit it started is in flight.
 *
 * Pages keep disabling their buttons with `form.processing` as before; this
 * only adds the visual spinner. Opt out with `data-no-auto-loading` on the
 * button or form. Short visits (< 140ms) never show the spinner.
 */
import { router } from '@inertiajs/vue3';

const SHOW_AFTER_MS = 140;
const SUBMIT_WINDOW_MS = 400;

let lastSubmitter: HTMLElement | null = null;
let lastSubmitAt = 0;
const active = new Set<HTMLElement>();
let showTimer = 0;

function clear() {
    window.clearTimeout(showTimer);
    active.forEach((button) => {
        button.removeAttribute('data-fl-loading');
        button.removeAttribute('aria-busy');
    });
    active.clear();
}

export function initializeSubmitLoading() {
    if (typeof document === 'undefined') {
        return;
    }

    document.addEventListener(
        'submit',
        (event) => {
            const form = event.target as HTMLFormElement | null;
            const submitter =
                (event as SubmitEvent).submitter ??
                form?.querySelector<HTMLElement>(
                    'button[type="submit"], button:not([type])',
                ) ??
                null;

            if (
                !submitter ||
                submitter.closest('[data-no-auto-loading]') ||
                !(submitter instanceof HTMLButtonElement)
            ) {
                lastSubmitter = null;

                return;
            }

            lastSubmitter = submitter;
            lastSubmitAt = performance.now();
        },
        true,
    );

    router.on('start', () => {
        const button = lastSubmitter;
        lastSubmitter = null;

        if (!button || performance.now() - lastSubmitAt > SUBMIT_WINDOW_MS) {
            return;
        }

        window.clearTimeout(showTimer);
        showTimer = window.setTimeout(() => {
            if (!button.isConnected) {
                return;
            }

            button.setAttribute('data-fl-loading', '');
            button.setAttribute('aria-busy', 'true');
            active.add(button);
        }, SHOW_AFTER_MS);
    });

    router.on('finish', clear);
}
