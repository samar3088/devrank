/**
 * Fetch the code of the pages this person can open, one after another in the
 * background, so a click only waits for the page's data. Admin/Analytics is
 * left out because it brings the chart library.
 */
export async function warmPages(pages, roles) {
    const isAdmin = roles.includes('super_admin') || roles.includes('sub_admin');

    for (const [path, load] of Object.entries(pages)) {
        if (path.includes('/Admin/') && (!isAdmin || path.endsWith('/Analytics.jsx'))) continue;
        if (path.includes('/Company/') && !roles.includes('company')) continue;
        try { await load(); } catch { return; } // offline: stop asking
    }
}
