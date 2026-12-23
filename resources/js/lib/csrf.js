/** Headers for a hand-written fetch(): Laravel's XSRF cookie, sent back as a header. */
export function csrfHeaders() {
    const match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/);

    return { 'X-XSRF-TOKEN': match ? decodeURIComponent(match[1]) : '', Accept: 'application/json' };
}
