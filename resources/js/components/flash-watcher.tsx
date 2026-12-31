import { router } from '@inertiajs/react';
import { useEffect } from 'react';
import { toast } from 'sonner';

interface FlashProps { flash?: { success?: string; error?: string; warning?: string } }

/**
 * Surfaces server flash messages as toasts on every page, app-wide. Mounted once
 * outside the Inertia page tree, so it reads props via the global router (NOT
 * usePage(), which needs the page context).
 *
 * Laravel flash is one-shot — a controller's ->with('success'/'flash_error'/…)
 * is present only on the immediate redirect target and gone on the next request —
 * so we simply toast whatever's present on each navigation; it never repeats.
 * This means every action that redirects with a message gives the user feedback
 * without each page having to wire it up.
 *
 * Inertia fires no 'navigate' when a visit ends on the page it started from (a
 * form refused with back()), which hid every such error: a buyer pressed Pay and
 * nothing happened. Those errors and warnings are caught on 'success'. Successes
 * there are left to the page, as many show their own.
 */
export function FlashWatcher() {
    useEffect(() => {
        // Both events can carry the same message, and a partial reload keeps the
        // page's old one: each is shown once.
        let shown: FlashProps['flash'];

        const show = (props?: FlashProps, stayed = false) => {
            const flash = props?.flash;

            if (!flash || flash === shown) {
                return;
            }

            shown = flash;

            if (flash.success && !stayed) {
                toast.success(flash.success);
            }

            if (flash.error) {
                toast.error(flash.error);
            }

            if (flash.warning) {
                toast.warning(flash.warning);
            }
        };

        // Initial page (e.g. a full-page redirect straight into a flashed page).
        try {
            const el = document.getElementById('app');

            if (el?.dataset.page) {
                show(JSON.parse(el.dataset.page).props as FlashProps);
            }
        } catch {
            /* ignore malformed initial payload */
        }

        // Subsequent Inertia navigations (the common case: redirect after a POST).
        const offNavigate = router.on('navigate', (event) => show(event.detail.page.props as FlashProps));
        const offSuccess = router.on('success', (event) => show(event.detail.page.props as FlashProps, true));

        return () => {
            offNavigate();
            offSuccess();
        };
    }, []);

    return null;
}
