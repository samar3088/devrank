/**
 * The live server closes a connection after about 5 seconds without a request, and
 * opening a new one takes about half a second. So after a pause, ask for one tiny file
 * as soon as the person does something: the connection is then open before the click.
 * (A "preconnect" link does not do this: Chrome opened no connection for it after the first.)
 */
export function openAhead(router) {
    if (navigator.connection?.saveData) return;
    let last = Date.now(), asked = 0;
    router.on('finish', () => { last = Date.now(); asked = 0; });
    const open = (e) => {
        // Enter and Space are the action itself: too late, and asking now would hold it up.
        if (e.key === 'Enter' || e.key === ' ' || asked >= 20 || Date.now() - last < 4500) return;
        last = Date.now();
        asked++;
        fetch('/robots.txt', { method: 'HEAD', cache: 'no-store' }).catch(() => {});
    };
    for (const event of ['pointermove', 'scroll', 'keydown']) {
        window.addEventListener(event, open, { passive: true, capture: true });
    }
}
