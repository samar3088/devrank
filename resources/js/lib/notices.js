import { router } from '@inertiajs/react';
import { csrfHeaders } from '@/lib/csrf';

/** Open a notice at once; "read" is saved in the background (keepalive outlives the page). */
export function openNotice(n) {
    let saved = Promise.resolve();
    if (!n.read_at) {
        saved = fetch(`/notifications/${n.id}/read`, {
            method: 'POST', headers: csrfHeaders(), credentials: 'same-origin', keepalive: true,
        }).catch(() => { /* stays unread */ });
    }
    if (n.url) router.visit(n.url);

    return saved;
}
