// Renders real pages to HTML with made-up props and checks what a visitor reads.
// Run: npm run test:pages
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, readdirSync, rmSync, writeFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { build } from 'esbuild';
import { createElement } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';

const JS = fileURLToPath(new URL('../../resources/js/', import.meta.url));

const STUBS = {
    '@inertiajs/react': `
        import { createElement as h } from 'react';
        export const Head = () => null;
        export const Link = ({ children, preserveScroll, method, as, ...p }) => h('a', p, children);
        export const usePage = () => ({ props: globalThis.pageProps, url: '/' });
        export const useForm = data => ({ data: { ...data, ...globalThis.formData }, errors: globalThis.formErrors ?? {}, processing: false, setData() {}, post() {}, put() {}, reset() {} });
        export const router = {};`,
    '@/Layouts/MainLayout': `export default ({ children }) => children;`,
    '@/Layouts/CompanyLayout': `export default ({ children }) => children;`,
    '@/Components/NotificationBell': `export default () => null;`,
};
// Just enough of React to run one component's effects by hand.
const FAKE_REACT = `
    const cells = [], effects = []; let at = 0;
    const next = init => { const i = at++; if (!(i in cells)) cells[i] = init(); return i; };
    export const useRef = v => cells[next(() => ({ current: v }))];
    export const useState = v => { const i = next(() => v); return [cells[i], n => { cells[i] = n; }]; };
    export const useEffect = (fn, deps) => {
        const i = next(() => null);
        if (!cells[i] || deps.some((d, n) => d !== cells[i][n])) { cells[i] = deps; effects.push(fn); }
    };
    export const jsx = (type, props) => { if (props.ref) props.ref.current = {}; return [props.children].flat().join(''); };
    export const jsxs = jsx;
    export const render = (Component, props) => {
        at = 0; Component(props); effects.splice(0).forEach(f => f()); at = 0; return Component(props);
    };`;

async function load(file, stubs = STUBS) {
    const { outputFiles } = await build({
        entryPoints: [JS + file], bundle: true, write: false, format: 'esm', platform: 'node', jsx: 'automatic', loader: { '.css': 'empty' }, logLevel: 'silent',
        external: stubs === STUBS ? ['react', 'react-dom', 'react/jsx-runtime'] : [],
        plugins: [{ name: 'stubs', setup(b) {
            b.onResolve({ filter: /.*/ }, a => a.path in stubs ? { path: a.path, namespace: 'stub' } : undefined);
            b.onLoad({ filter: /.*/, namespace: 'stub' }, a => ({ contents: stubs[a.path], resolveDir: JS }));
            b.onResolve({ filter: /^@\// }, a => b.resolve('./' + a.path.slice(2), { resolveDir: JS, kind: a.kind }));
        } }],
    });
    // Written next to this file so that "react" resolves to the project's own copy.
    const out = new URL(`./.bundle-${process.pid}-${Math.random().toString(36).slice(2)}.mjs`, import.meta.url);
    writeFileSync(out, outputFiles[0].text);
    try { return await import(out); } finally { rmSync(out); }
}

async function html(file, props) {
    globalThis.pageProps = { auth: { user: null }, flash: {}, filters: {}, ...props };
    return renderToStaticMarkup(createElement((await load(file)).default, globalThis.pageProps));
}

const JOB = {
    id: 1, title: 'QA Test job', slug: 'qa', job_type: 'contract', work_mode: 'remote', status: 'active', tags: [],
    salary_min: 500, salary_max: 800, salary_currency: 'INR', salary_period: 'hourly', applications_count: 0,
    company: { company_name: 'QA Test Ltd', trust_score: 90 }, expires_at: '2099-01-01', published_at: '2026-01-01',
};
const CANDIDATE = { user: { id: 1, roles: ['candidate'] } };

test('K: a job page shows only what the company entered, with the right pay period', async () => {
    const page = await html('Pages/JobBoard/Show.jsx', { job: JOB });
    assert.doesNotMatch(page, /Interview Process|screening|System Design|Negotiable|Annual CTC|LPA/i);
    assert.match(page, /₹500–800 per hour/);
});

test('K: yearly pay in rupees still reads as lakhs', async () => {
    const { formatSalary } = await load('lib/salary.js');
    const pay = (min, max, period = 'yearly', currency = 'INR') =>
        formatSalary({ salary_min: min, salary_max: max, salary_period: period, salary_currency: currency });
    assert.equal(pay(1200000, 1850000), '₹12–18.5 LPA');
    assert.equal(pay(1200000, null), 'From ₹12 LPA');
    assert.equal(pay(null, 1800000), 'Up to ₹18 LPA');
    assert.equal(pay(40000, 60000, 'monthly'), '₹40,000–60,000 per month');
    assert.equal(pay(90000, 120000, 'yearly', 'USD'), '$90,000–120,000 per year');
    assert.equal(pay(null, null), null);
    assert.equal(pay(1000, null, 'yearly', 'US'), 'From US 1,000 per year'); // a bad code must not blank the page
});

test('L: nothing is shared with an employer until the candidate ticks it', async () => {
    const page = await html('Pages/JobBoard/Show.jsx', {
        job: JOB, auth: CANDIDATE, canApply: true, shareable: { email: true, phone: true }, documents: { resumes: [], letters: [] },
    });
    assert.equal(page.match(/type="checkbox"/g).length, 2);
    assert.doesNotMatch(page, /type="checkbox"[^>]*checked/);
});

test('A file chosen by mistake can be removed when applying', async () => {
    const props = { job: JOB, auth: CANDIDATE, canApply: true, shareable: {}, documents: { resumes: [{ id: 7, name: 'Laravel résumé' }], letters: [] } };
    assert.doesNotMatch(await html('Pages/JobBoard/Show.jsx', props), /Remove file/);
    globalThis.formData = { resume: { name: 'wrong.pdf' } };
    try { assert.match(await html('Pages/JobBoard/Show.jsx', props), /Remove file/); } finally { delete globalThis.formData; }
});

test('Accepting interest does not promise a résumé', async () => {
    const page = await html('Pages/Interests/CandidateIndex.jsx', { requests: { data: [], links: [], total: 0 }, pending: 0 });
    assert.match(page, /hidden until you accept/);
    assert.doesNotMatch(page, /\(resume|phone/i);
});

test('Saved résumés and cover letters are offered when applying', async () => {
    const page = await html('Pages/JobBoard/Show.jsx', {
        job: JOB, auth: CANDIDATE, canApply: true, shareable: {},
        documents: { resumes: [{ id: 7, name: 'Laravel résumé' }], letters: [{ id: 9, name: 'Startup letter', body: 'Hello' }] },
    });
    assert.match(page, /<option value="7">Laravel résumé/);
    assert.match(page, /<option value="9">Startup letter/);
});

test('J: a job paid per hour can be edited as such', async () => {
    const page = await html('Pages/Company/Jobs/Edit.jsx', { job: JOB, tags: [] });
    assert.match(page, /<option value="hourly" selected="">Per Hour/);
});

test('N: a number follows its value after the first animation', async () => {
    const { run: show } = await load('../../tests/js/countup-harness.js', {
        react: FAKE_REACT, 'react/jsx-runtime': `export { jsx, jsxs } from 'react';`,
    });
    let seen, frames = [];
    globalThis.IntersectionObserver = class { constructor(cb) { seen = cb; } observe() {} disconnect() {} };
    globalThis.requestAnimationFrame = f => frames.push(f);
    try {
        show(5);
        seen([{ isIntersecting: true }]);
        const play = ms => frames.splice(0).forEach(f => f(performance.now() + ms));
        play(100);                       // part of the way to 5
        show(6);                        // the value changes while it is still counting
        play(5000);
        assert.equal(show(6), '6');
        assert.equal(show(7), '7');     // and again after it has finished
    } finally {
        delete globalThis.IntersectionObserver;
        delete globalThis.requestAnimationFrame;
    }
});

test('E: the home page ranking and figures are the ones the server sent', async () => {
    const page = await html('Pages/Home.jsx', {
        stats: { developers: 12, hiring: 3 },
        top: [{ id: 5, rank: 1, name: 'QA Test Dev', location: 'Pune', score: 1234, human_score: 0 }],
    });
    assert.match(page, /QA Test Dev/);
    assert.match(page, /1,234/);
    assert.doesNotMatch(page, /Infosys BPM|Meera Nair|4,820|#1 Globally|Updated hourly/);
    assert.doesNotMatch(readFileSync(JS + 'Pages/Home.jsx', 'utf8'), /24800|1340|end=\{98\}/);

    const empty = await html('Pages/Home.jsx', { stats: { developers: 0, hiring: 0 }, top: [] });
    assert.doesNotMatch(empty, /Top Ranked Developers/);
});

test('O: a public profile shows no certificates or interview figures the site does not have', async () => {
    const page = await html('Pages/PublicProfile/CandidateProfile.jsx', {
        user: { id: 1, name: 'QA Test Dev', total_rank_score: 10 }, tag_rankings: [], recent_answers: [], rank_position: 1,
    });
    assert.match(page, /QA Test Dev/);
    assert.match(page, /Forum Answers/);
    assert.doesNotMatch(page, /Certifications|Interviews/);
    assert.doesNotMatch(readFileSync(JS + 'Pages/PublicProfile/CandidateProfile.jsx', 'utf8'), /Verified by Admin|AWS|Screenings Done/);
});

test('P: the home page has no invented quotes or score, and names only badges a company can get', async () => {
    const page = await html('Pages/Home.jsx', { stats: { developers: 1, hiring: 1 }, top: [] });
    assert.doesNotMatch(page, /What People Say|Harshit Rao|Arjun Kumar|Priya Sharma|Trust Score \/ 100/);
    const badges = [...page.matchAll(/class="badge-card[^>]*>([^<]+)/g)].map(m => m[1]);
    const awarded = readFileSync(JS + 'Pages/PublicProfile/CompanyProfile.jsx', 'utf8');
    assert.ok(badges.length > 0);
    assert.deepEqual(badges.filter(b => !awarded.includes(b)), []);
});

test('Q: an applicant without a shared location shows none', async () => {
    const page = await html('Pages/Company/Jobs/Applicants.jsx', {
        job: JOB, statuses: ['applied'], applicants: { total: 1, data: [{ id: 1, status: 'applied', applied_at: '1 day ago', shared_contact: null,
            candidate: { id: 5, name: 'QA Test Dev', initials: 'QD', rank_score: 10, human_score: 0 } }], links: [] },
    });
    assert.match(page, /QA Test Dev/);
    assert.doesNotMatch(page, /Location/);
});

test('S: content that appears later, such as a tab, is revealed too', async () => {
    const { initReveal } = await load('lib/reveal.js');
    const watched = [], shown = [];
    let changed;
    globalThis.document = {
        body: {}, documentElement: { classList: { add() {} } },
        querySelectorAll: q => q.includes(':not(.is-revealed)') ? shown : [],
    };
    globalThis.requestAnimationFrame = f => f();
    globalThis.IntersectionObserver = class { observe(el) { watched.push(el); } };
    globalThis.MutationObserver = class { constructor(cb) { changed = cb; } observe() {} };
    const timer = globalThis.setTimeout;
    globalThis.setTimeout = () => 0; // the 1.5 s safety net is not what is tested
    try {
        initReveal();
        const panel = { nodeType: 1, matches: () => true, querySelector: () => null, classList: { add() {} } };
        shown.push(panel);
        changed?.([{ addedNodes: [{ nodeType: 3 }, panel] }]);
        assert.ok(watched.includes(panel));
    } finally {
        globalThis.setTimeout = timer;
        for (const g of ['document', 'requestAnimationFrame', 'IntersectionObserver', 'MutationObserver']) delete globalThis[g];
    }
});

test('T: a company profile has no made-up counts, empty tabs or buttons that do nothing', async () => {
    const page = await html('Pages/PublicProfile/CompanyProfile.jsx', { company: { id: 1, company_name: 'QA Test Ltd', trust_score: 90 }, active_jobs: [] });
    const tabs = [...page.matchAll(/class="profile-tab [^>]*>([^<]+)/g)].map(m => m[1]);
    assert.equal(tabs.length, 3);
    assert.doesNotMatch(page, /\(28\)|\(42\)|Follow/);
    const source = readFileSync(JS + 'Pages/PublicProfile/CompanyProfile.jsx', 'utf8');
    assert.deepEqual(source.match(/<button[\s\S]*?<\/button>/g).filter(b => !b.includes('onClick')), []);
    assert.doesNotMatch(readFileSync(JS + 'Pages/Home.jsx', 'utf8'), /feedback quality|work environment reviews/);
});

test('F: saved searches can be read, opened and removed', async () => {
    const page = await html('Pages/Candidate/SavedSearches.jsx', { searches: [
        { id: 1, name: 'Remote PHP', summary: 'php, remote', url: '/jobs?search=php', alerts: true },
        { id: 2, name: 'Everything', summary: 'All jobs', url: '/jobs', alerts: true },
    ] });
    assert.match(page, /href="\/jobs\?search=php"/);
    assert.match(page, /Remove Remote PHP/);
    assert.match(page, /All jobs/);
});

test('G and K: no page promises what the site does not do', () => {
    const files = readdirSync(JS, { recursive: true }).filter(f => f.endsWith('.jsx'));
    const claims = /none self-reported|no ghosting guaranteed|verifies human authorship|free (first )?screening|complete verified interviews|platform demand signals|5-Pillar Verified/i;
    assert.deepEqual(files.filter(f => claims.test(readFileSync(JS + f, 'utf8'))), []);
});

test('H: page grids give way on a phone instead of pushing the page sideways', () => {
    const pages = readdirSync(JS, { recursive: true }).filter(f => f.endsWith('.jsx'));
    const fixed = /gridTemplateColumns: *['"`](?!repeat\(auto-(fit|fill)|repeat\(3, minmax\(0)/;
    assert.deepEqual(pages.filter(f => fixed.test(readFileSync(JS + f, 'utf8'))), [], 'use grid-2, grid-4 or layout-sidebar-right');

    // A plain 1fr column grows to its widest child, so a wide table or tab bar widens the whole page.
    const CSS = JS + '../css/';
    const layouts = { 'app.css': '.layout-sidebar-right', 'layouts/admin.css': '.admin-layout', 'layouts/company.css': '.dash-layout', 'pages/public-profile.css': '.profile-layout', 'pages/job-detail.css': '.job-detail-layout' };
    for (const [file, name] of Object.entries(layouts)) {
        const rules = [...readFileSync(CSS + file, 'utf8').matchAll(/([^{}]+)\{([^{}]*)\}/g)].filter(m => m[1].trim().endsWith(name) && m[2].includes('grid-template-columns'));
        assert.ok(rules.length >= 2, name);
        for (const rule of rules) assert.match(rule[2], /minmax\(0, 1fr\)/, `${file} ${name}`);
    }
    assert.match(readFileSync(CSS + 'layouts/admin.css', 'utf8'), /\.admin-table-wrap \{[^}]*overflow-x: auto/);
});

test('U: the location switch is off until the candidate turns it on, and says who can see it', async () => {
    const page = on => html('Pages/Candidate/Profile.jsx', { auth: { user: { id: 3 } }, profile: { name: 'QA Test', show_location: on }, documents: { resumes: [], letters: [] } });
    const box = async on => (await page(on)).match(/<label[^>]*>(<input type="checkbox"[^>]*>)Show my location publicly/)[1];
    assert.doesNotMatch(await box(false), /checked/);
    assert.match(await box(true), /checked/);
    assert.match(await page(false), /companies whose interest you accepted/);
});

test('H: the phone header drops the company name, which would push into the logo', () => {
    const css = readFileSync(JS + '../css/layouts/main.css', 'utf8');
    for (const name of ['nav-company-name', 'nav-admin-badge']) assert.match(css.slice(css.indexOf('@media (max-width: 768px)')), new RegExp(`\\.${name}[^}]*display: none`));
});

test('U: a hidden location is left out, never replaced by an invented one', async () => {
    const user = { id: 3, name: 'QA Test', headline: 'Tester', location: null, total_rank_score: 0 };
    assert.doesNotMatch(await html('Pages/PublicProfile/CandidateProfile.jsx', { user, recent_answers: [], tag_rankings: [] }), /India/);
    for (const f of ['Leaderboard/Index', 'PublicProfile/CandidateProfile', 'PublicProfile/CompanyProfile', 'Company/Talent']) {
        assert.doesNotMatch(readFileSync(JS + `Pages/${f}.jsx`, 'utf8'), /location \|\| '(?!—)/, f);
    }
});

test('W: no page works out a rank from the points', () => {
    const files = readdirSync(JS, { recursive: true }).filter(f => f.endsWith('.jsx'));
    assert.deepEqual(files.filter(f => /score \/ \d+/.test(readFileSync(JS + f, 'utf8'))), []);
});

test('AA: phones get a menu button that opens the main links', async () => {
    const page = await html('Layouts/MainLayout.jsx', {});
    const button = page.match(/<button[^>]*class="nav-menu-btn"[^>]*>/)?.[0] ?? '';
    assert.match(button, /aria-expanded="false"/);
    assert.match(button, /aria-label="Menu"/);
    const id = button.match(/aria-controls="([^"]+)"/)[1];
    const links = page.slice(page.indexOf(`id="${id}"`), page.indexOf('nav-actions'));
    for (const href of ['/forum', '/leaderboard', '/jobs', '/quiz', '/challenges', '/interviews', '/salaries']) assert.match(links, new RegExp(`href="${href}"`));
    const css = readFileSync(JS + '../css/layouts/main.css', 'utf8');
    const phone = css.slice(css.indexOf('@media (max-width: 768px)'));
    assert.match(css.slice(0, css.indexOf('@media (max-width: 768px)')), /\.nav-menu-btn \{\s*display: none/);
    assert.match(phone, /\.nav-links\.open \{[^}]*display: flex/);
    assert.match(phone, /\.nav-menu-btn \{[^}]*display: inline-flex/);
});

test('Reply time reads the same on the job page and the company profile', async () => {
    const company = { id: 1, name: 'QA', company_name: 'QA Test Ltd', trust_score: 90 };
    for (const [days, text] of [[null, 'No reply history yet'], [1, 'Usually replies within a day'], [3, 'Usually replies in 3 days']]) {
        assert.match(await html('Pages/JobBoard/Show.jsx', { job: JOB, reply_days: days }), new RegExp(text));
        assert.match(await html('Pages/PublicProfile/CompanyProfile.jsx', { company, active_jobs: [], reply_days: days }), new RegExp(text));
    }
    // The badge follows real answers, not the trust score a company starts with.
    for (const [days, badge] of [[null, false], [3, true], [4, false]]) {
        assert.equal(/⚡ Fast/.test(await html('Pages/PublicProfile/CompanyProfile.jsx', { company, active_jobs: [], reply_days: days })), badge);
    }
});

test('A company sees why its job was closed and what to do', async () => {
    const closed = { ...JOB, status: 'closed', closed_for_silence_at: '2026-12-22' };
    const applicants = { data: [], links: [], total: 0 };
    const pages = [
        ['Pages/Company/Jobs/Index.jsx', job => ({ jobs: { data: [job], links: [], last_page: 1, total: 1 }, filters: { status: 'all' } })],
        ['Pages/Company/Jobs/Edit.jsx', job => ({ job, tags: [] })],
        ['Pages/Company/Jobs/Applicants.jsx', job => ({ job, applicants, statuses: [], slaDays: 14, closeDays: 21, slaOverdue: 0, awaitingCount: 1 })],
    ];
    for (const [file, props] of pages) {
        assert.match(await html(file, props(closed)), /closed because applicants were left waiting/i, file);
        assert.doesNotMatch(await html(file, props(JOB)), /left waiting/i, file);
    }
    assert.match(await html(pages[2][0], pages[2][1](JOB)), /closes by itself after 21 days/);
});

test('An applicant opening a closed job reads that it is closed', async () => {
    const props = { auth: CANDIDATE, hasApplied: true, shareable: {}, documents: { resumes: [], letters: [] } };
    const closed = await html('Pages/JobBoard/Show.jsx', { ...props, isOpen: false, job: { ...JOB, status: 'closed' } });
    assert.match(closed, /no longer open/);
    assert.doesNotMatch(closed, /days left|Save Job/);
    assert.doesNotMatch(await html('Pages/JobBoard/Show.jsx', { ...props, isOpen: true, job: JOB }), /no longer open/);
});

test('The salary is required when posting and editing a job', async () => {
    for (const [file, props] of [['Pages/Company/Jobs/Create.jsx', { tags: [], monthlyPostsRemaining: 5 }], ['Pages/Company/Jobs/Edit.jsx', { job: JOB, tags: [] }]]) {
        const page = await html(file, props);
        assert.equal(page.match(/<input type="number"[^>]*required=""[^>]*min="1"/g)?.length, 2, file);
        assert.doesNotMatch(page, /Salary \(Optional\)/);
    }
    assert.doesNotMatch(await html('Pages/Company/Jobs/Edit.jsx', { job: { ...JOB, status: 'closed' }, tags: [] }), /required=""[^>]*min="1"/);
});

test('A form is ready for the next change while its message still shows', async () => {
    // Inertia waits for whatever onSuccess returns, so the message must not return a promise.
    assert.equal((await load('lib/dialog.jsx')).toast('Limits saved'), undefined);
});

test('My applications shows where each one stands and why it ended', async () => {
    const row = { id: 1, title: 'QA Test job', slug: 'qa-test-job', company: 'QA Test Ltd', status: 'applied', reason: null, applied_at: '2026-12-20T10:00:00Z', answered_at: null };
    const page = rows => html('Pages/Candidate/Applications.jsx', { applications: { data: rows, last_page: 1 } });

    assert.match(await page([row]), /href="\/jobs\/qa-test-job"[\s\S]*Waiting for an answer/);
    const rejected = { ...row, status: 'rejected', reason: 'We need <b>more</b> experience.', answered_at: '2026-12-22T10:00:00Z' };
    assert.match(await page([rejected]), /Not selected[\s\S]*Reason from the company[\s\S]*We need &lt;b&gt;more&lt;\/b&gt; experience\./);
    assert.match(await page([{ ...rejected, reason: null }]), /No reason was recorded/);
    assert.doesNotMatch(await page([{ ...row, slug: null }]), /href="\/jobs\//);
    assert.match(await page([]), /No applications yet/);
});

test('The edit page tells how to open an expired job again', async () => {
    const page = (job, needsNewPeriod) => html('Pages/Company/Jobs/Edit.jsx', { job: { ...JOB, ...job }, tags: [], expiryDays: 30, needsNewPeriod });
    assert.match(await page({ status: 'expired' }, true), /<option value="expired" selected="">[\s\S]*Set it to Active to open it for another 30 days[\s\S]*one of your job posts/);
    assert.match(await page({ status: 'paused' }, true), /another 30 days/);
    assert.doesNotMatch(await page({}, false), /value="expired"|another 30 days/);
});

test('Speed: a notice opens its page without waiting for "read" to be saved', async () => {
    const visits = globalThis.visits = [];
    const { openNotice } = await load('lib/notices.js', { '@inertiajs/react': `export const router = { visit: u => globalThis.visits.push(u) };` });
    const sent = [];
    globalThis.document = { cookie: '' };
    globalThis.fetch = (url, options) => { sent.push([url, options]); return new Promise(() => {}); }; // never answers
    try {
        openNotice({ id: 7, read_at: null, url: '/my-applications' });
        assert.deepEqual(visits, ['/my-applications']);
        assert.equal(sent[0][0], '/notifications/7/read');
        assert.equal(sent[0][1].method, 'POST');
        assert.equal(sent[0][1].keepalive, true); // survives the page change
        openNotice({ id: 8, read_at: '2026-01-01', url: '/hires' });
        assert.equal(sent.length, 1);
    } finally { delete globalThis.document; delete globalThis.fetch; delete globalThis.visits; }
});

test('Speed: opening a page asks for the notices once, not twice', async () => {
    let asked = 0;
    const on = {};
    globalThis.on = (event, f) => { on[event] = f; return () => {}; };
    const { run } = await load('../../tests/js/bell-harness.js', {
        react: FAKE_REACT + 'export const useCallback = f => cells[next(() => f)];', 'react/jsx-runtime': `export { jsx, jsxs } from 'react';`,
        '@inertiajs/react': `export const usePage = () => ({ props: { auth: { user: { id: 1, verified: true } } } }); export const router = { on: (e, f) => globalThis.on(e, f) }; export const Link = () => null;`,
        '@/lib/echo': `export const getEcho = () => null;`,
    });
    const interval = globalThis.setInterval;
    globalThis.setInterval = () => 0;
    globalThis.document = { cookie: '', addEventListener() {}, removeEventListener() {} };
    globalThis.fetch = () => { asked++; return new Promise(() => {}); };
    try {
        run();
        on.finish(); // the visit that opened this page
        assert.equal(asked, 1);
        on.start?.(); on.finish(); // "Mark all read" on this page: ask again, even while the first request runs
        assert.equal(asked, 2);
    } finally { globalThis.setInterval = interval; delete globalThis.document; delete globalThis.fetch; delete globalThis.on; }
});

test('Speed: the code of the other pages is fetched in the background, only what this person can open', async () => {
    const { warmPages } = await load('lib/warmPages.js');
    const run = async (roles, broken) => {
        const got = [];
        const page = n => [`./Pages/${n}.jsx`, async () => { got.push(n); if (n === broken) throw new Error('offline'); }];
        await warmPages(Object.fromEntries(['Admin/Users', 'Admin/Analytics', 'Company/Talent', 'Dashboard/CandidateDashboard', 'Forum/Index'].map(page)), roles);
        return got;
    };
    assert.deepEqual(await run([]), ['Dashboard/CandidateDashboard', 'Forum/Index']);
    assert.deepEqual(await run(['company']), ['Company/Talent', 'Dashboard/CandidateDashboard', 'Forum/Index']);
    assert.deepEqual(await run(['sub_admin']), ['Admin/Users', 'Dashboard/CandidateDashboard', 'Forum/Index']); // the charts stay out
    assert.deepEqual(await run(['company'], 'Company/Talent'), ['Company/Talent']); // offline: stop asking
});

test('Speed: a long list appears within a quarter of a second, however many rows it has', async () => {
    const { scanReveal } = await load('lib/reveal.js');
    const kids = Array.from({ length: 20 }, () => { const s = {}; return { s, style: { getPropertyValue: k => s[k], setProperty: (k, v) => { s[k] = v; } }, classList: { add() {} } }; });
    const list = { dataset: { revealStagger: '80' }, querySelectorAll: () => kids };
    globalThis.document = { querySelectorAll: q => q === '[data-reveal-stagger]' ? [list] : [] };
    try {
        scanReveal();
        assert.equal(kids[1].s['--reveal-delay'], '80ms');
        assert.equal(kids[19].s['--reveal-delay'], '240ms');
    } finally { delete globalThis.document; }
});

test('Speed: links inside the site do not load the whole site again', () => {
    const plain = readdirSync(JS, { recursive: true }).filter(f => f.endsWith('.jsx')).flatMap(f =>
        (readFileSync(JS + f, 'utf8').match(/<a\b[^>]*?href=(?:"\/|\{`\/)[^>]*>/g) ?? [])
            .filter(tag => !/target="_blank"|\/documents\/|\/resume|data-export|auth\/github/.test(tag))
            .map(tag => `${f}: ${tag}`));
    assert.deepEqual(plain, []);
});

test('Speed: the connection is opened again when the person does something after a pause', async () => {
    const { openAhead } = await load('lib/openAhead.js');
    const asked = [], on = {}, now = Date.now;
    const browser = Object.getOwnPropertyDescriptor(globalThis, 'navigator');
    let time = 100000, visitEnds;
    Date.now = () => time;
    globalThis.fetch = (url, o) => { asked.push([url, o.method, o.cache]); return Promise.reject(new Error('offline')); }; // must not surface
    globalThis.window = { addEventListener(e, f, o) { assert.equal(o.passive, true); on[e] = f; } };
    try {
        openAhead({ on: (e, f) => { assert.equal(e, 'finish'); visitEnds = f; } });
        on.pointermove({});
        assert.equal(asked.length, 0); // the page has only just opened
        for (const e of ['pointermove', 'scroll', 'keydown']) { time += 4500; on[e]({ key: 'a' }); on[e]({ key: 'a' }); }
        assert.equal(asked.length, 3); // once for each pause
        assert.deepEqual(asked[0], ['/robots.txt', 'HEAD', 'no-store']); // a small file: no page, no session
        time += 4000; visitEnds(); time += 4000; on.scroll({});
        assert.equal(asked.length, 3); // a visit has just used the connection
        time += 4500; on.keydown({ key: 'Enter' }); on.keydown({ key: ' ' });
        assert.deepEqual([asked.length, on.pointerdown], [3, undefined]); // the action itself: asking now would only hold it up
        for (let i = 0; i < 50; i++) { time += 4500; on.scroll({}); }
        assert.equal(asked.length, 23); // a long read or a long post does not ask for ever
        visitEnds(); time += 4500; on.scroll({});
        assert.equal(asked.length, 24); // it starts again after the next visit
        on.scroll = undefined;
        Object.defineProperty(globalThis, 'navigator', { value: { connection: { saveData: true } }, configurable: true });
        openAhead({ on() {} });
        assert.equal(on.scroll, undefined); // data saver is on
        await new Promise(r => setImmediate(r));
    } finally { Date.now = now; delete globalThis.window; delete globalThis.fetch; delete globalThis.navigator; if (browser) Object.defineProperty(globalThis, 'navigator', browser); }
});

/** Fields a screen reader would announce without a name. */
const unnamed = page => (page.match(/<(input|select|textarea)\b[^>]*>/g) ?? []).filter(tag =>
    !/type="(hidden|file|checkbox)"|aria-label="[^"]+"/.test(tag) && !page.includes(`for="${tag.match(/ id="([^"]+)"/)?.[1]}"`));

const JOB_FORMS = [['Pages/Company/Jobs/Create.jsx', { tags: [], monthlyPostsRemaining: 5 }], ['Pages/Company/Jobs/Edit.jsx', { job: JOB, tags: [] }]];

test('Jobs: posting and editing offer the same choices, and every field has a name', async () => {
    const choices = [];
    for (const [file, props] of JOB_FORMS) {
        const page = await html(file, props);
        assert.deepEqual(unnamed(page), [], file);
        assert.match(page, /Minimum 50 characters/);
        choices.push([...page.matchAll(/<option value="([^"]*)"/g)].map(m => m[1]).filter(v => !['paused', 'closed', 'active'].includes(v)));
    }
    assert.deepEqual(choices[0], choices[1]);
    for (const value of ['principal', 'manager', 'USD', 'hourly']) assert.ok(choices[0].includes(value), value);
});

test('Jobs: a refused job form says why, whatever the reason', async () => {
    const reasons = ['title', 'description', 'requirements', 'benefits', 'job_type', 'work_mode', 'location', 'experience_level', 'experience_range',
        'salary_min', 'salary_max', 'salary_currency', 'salary_period', 'tags', 'tags.3', 'limit'];
    globalThis.formErrors = Object.fromEntries(reasons.map(r => [r, `QA wrong ${r}.`]));
    try {
        for (const [file, props] of JOB_FORMS) {
            const page = await html(file, props);
            for (const reason of reasons) assert.ok(page.includes(`QA wrong ${reason}.`), `${file}: ${reason}`);
        }
    } finally { delete globalThis.formErrors; }
});

test('Jobs: a skill that is no longer offered does not block saving the job', async () => {
    const page = await html('Pages/Company/Jobs/Edit.jsx', { job: { ...JOB, tags: [{ id: 5, name: 'Kept' }, { id: 6, name: 'Gone' }] }, tags: [{ id: 5, name: 'Kept' }] });
    assert.match(page, />1 \/ 10|1<!-- --> \/ 10/);
});

test('Jobs: the board offers every skill and level, and shows the real trust score', async () => {
    const tags = Array.from({ length: 45 }, (_, i) => ({ id: i + 1, name: `Skill ${i + 1}` }));
    const board = score => html('Pages/JobBoard/Index.jsx', {
        jobs: { data: [{ ...JOB, company: { company_name: 'QA', trust_score: score } }], total: 1, last_page: 1 }, tags, filters: { tag: 40 }, savedJobIds: [],
    });
    const page = await board(0);
    assert.match(page, /<option value="45">Skill 45<\/option>/);
    assert.match(page, /<option value="40" selected="">/);
    assert.match(page, />Principal</);
    assert.match(page, />Manager</);
    assert.deepEqual(unnamed(page), []);
    assert.doesNotMatch(page, /★|—\/100/);
    assert.match(page, /0(<!-- -->)?\/100/);
    assert.match(await board(80), /★★★★/);
});

test('Jobs: the company list has a tab for paused jobs and none for drafts', async () => {
    const page = await html('Pages/Company/Jobs/Index.jsx', { jobs: { data: [], links: [], last_page: 1, total: 0 }, filters: { status: 'all' } });
    assert.match(page, />Paused</);
    assert.doesNotMatch(page, />Draft</);
    assert.deepEqual(unnamed(page), []);
});

test('Jobs: the job page keeps paragraphs and tells each visitor what applies to them', async () => {
    const show = props => html('Pages/JobBoard/Show.jsx', { job: { ...JOB, description: 'One.\n\nTwo.' }, isOpen: true, applyLimit: 7, canApply: true, ...props });
    const page = await show({ auth: CANDIDATE });
    assert.match(page, /white-space:pre-line[^>]*>One\.\n\nTwo\./);
    assert.match(page, /Apply Now/);
    assert.match(await show({ auth: CANDIDATE, canApply: false }), /all 7 applications/);
    const admin = await show({ auth: { user: { id: 1, roles: ['super_admin'] } }, canApply: false });
    assert.match(admin, /Only candidates can apply/);
    assert.doesNotMatch(admin, /applications for this month/);
    const closed = await show({ auth: CANDIDATE, hasApplied: true, isOpen: false, job: { ...JOB, company: null } });
    assert.match(closed, /no longer open/);
    assert.match(closed, /Closed account/);
    assert.doesNotMatch(closed, /days left|Save Job/);
});

test('Jobs: a hired, withdrawn or closed-account applicant has no controls', async () => {
    const row = a => html('Pages/Company/Jobs/Applicants.jsx', {
        job: { ...JOB, salary_currency: 'USD' }, statuses: ['applied', 'rejected'], slaDays: 14, closeDays: 21, slaOverdue: 0, awaitingCount: 0,
        applicants: { data: [{ id: 1, status: 'applied', applied_at: 'today', candidate: { id: 9, name: 'QA Person', initials: 'QP' }, ...a }], total: 1, links: [] },
    });
    assert.match(await row({}), /Mark hired/);
    assert.deepEqual(unnamed(await row({})), []);
    assert.doesNotMatch(await row({ status: 'rejected' }), /Mark hired/);
    const gone = await row({ candidate: null });
    assert.match(gone, /Closed account/);
    assert.doesNotMatch(gone, /candidate\/undefined|<select|Mark hired/);
    for (const a of [{ status: 'hired', hire: { status: 'pending' } }, { status: 'withdrawn' }]) assert.doesNotMatch(await row(a), /<select|Confirm rejection/);
});

test('Jobs: salary figures read in lakhs, and the range appears only when there is one', async () => {
    const group = { count: 5, median: 2550000, p25: null, p75: null, label: 'Mid' };
    const page = overall => html('Pages/Salaries/Index.jsx', { data: { available: true, currency: 'INR', min_sample: 5, range_sample: 10, shared_count: 5, verified_count: 9, overall, by_level: [overall], by_role: [] } });
    const few = await page(group);
    assert.match(few, /₹25\.5 lakh/);
    assert.match(few, /10 people/);
    assert.doesNotMatch(few, /₹0|null|₹3M/);
    assert.match(await page({ ...group, count: 10, p25: 1950000, p75: 12050000 }), /₹19\.5 lakh – ₹1\.21 crore/);
});

test('Jobs: sharing a salary can be stopped where it was started, with an honest promise', async () => {
    const hire = { id: 1, company: 'QA', company_id: 2, role_title: 'QA', status: 'verified', offered_salary: 1500000, salary_currency: 'INR', salary_period: 'yearly', salary_shared: true };
    const page = h => html('Pages/Hires/Index.jsx', { hires: [{ ...hire, ...h }] });
    assert.match(await page({}), /type="checkbox"[^>]*checked=""/);
    const off = await page({ salary_shared: false });
    assert.match(off, /type="checkbox"/);
    assert.doesNotMatch(off, /checked=""|be identified/);
    assert.doesNotMatch(await page({ status: 'declined' }), /type="checkbox"/);
    const privacy = readFileSync(JS + 'Pages/Legal/Privacy.jsx', 'utf8');
    assert.match(privacy, /stop sharing at any time/);
    // The middle of five salaries is one of the five, so nothing may promise otherwise.
    assert.doesNotMatch(privacy + readFileSync(JS + 'Pages/Salaries/Index.jsx', 'utf8'), /never your own\s+figure|never one person|can be\s+worked out/);
});

test('Jobs: a candidate can withdraw only what is still undecided', async () => {
    const page = can_withdraw => html('Pages/Candidate/Applications.jsx', { applications: { data: [{ id: 1, title: 'QA', slug: 'qa', status: 'applied', applied_at: '2026-12-01', can_withdraw }], last_page: 1 } });
    assert.match(await page(true), /Withdraw/);
    assert.doesNotMatch(await page(false), /Withdraw/);
});

test('Jobs: styles nobody uses are gone', () => {
    assert.doesNotMatch(readFileSync(JS + '../css/pages/job-detail.css', 'utf8'), /\.benefit/);
});

// ── Forum ─────────────────────────────────────────────────────────
const REPLY = { id: 7, user_id: 2, body: '<p>QA answer</p>', is_accepted: false, is_liked: false, likes_count: 3, created_at: '2026-12-01', edited_at: null, user: { name: 'QA Author', total_rank_score: 5 } };
const pageOf = (data, more = {}) => ({ data, total: data.length, current_page: 1, last_page: 1, links: [], ...more });
const TOPIC = {
    topic: { id: 5, user_id: 1, slug: 'qa', title: 'QA Test question', body: '<p>QA body</p>', status: 'open', replies_count: 1, views_count: 3, created_at: '2026-12-01', tags: [], user: { name: 'QA Asker' }, category: { id: 4, name: 'QA', slug: 'qa' } },
    replies: pageOf([REPLY]), canDelete: false,
};
const as = (id, role) => ({ user: { id, roles: [role] } });
const topicPage = (props = {}) => { globalThis.window = { location: { href: 'https://devrank.test/forum/qa' } }; return html('Pages/Forum/Topic.jsx', { ...TOPIC, ...props }); };

test('Forum: each reader of a question sees the buttons that work for them', async () => {
    const asker = await topicPage({ auth: as(1, 'candidate') });
    assert.match(asker, /href="\/forum\/5\/edit"/);
    assert.match(asker, /✓ Accept/);
    assert.doesNotMatch(asker, /Delete Topic/);   // someone answered
    assert.match(await topicPage({ auth: as(1, 'candidate'), canDelete: true }), /Delete Topic/);

    const company = await topicPage({ auth: as(9, 'company') });
    assert.match(company, /Company accounts cannot post/);
    assert.equal(company.match(/>Report</g).length, 2);   // question and answer

    const admin = await topicPage({ auth: as(8, 'super_admin') });
    assert.doesNotMatch(admin, /Compan(y|ies) (accounts )?cannot/);
    assert.match(admin, />Hide</);
    assert.match(admin, /Manage question/);
    assert.doesNotMatch(await topicPage(), />Report<|>Hide</);
});

test('Forum: "edited" and names tell the truth', async () => {
    const page = await topicPage({ replies: pageOf([{ ...REPLY, updated_at: '2026-12-09' }]) });
    assert.doesNotMatch(page, /\(edited\)/);
    assert.match(page, /QA Author/);
    const gone = await topicPage({ replies: pageOf([{ ...REPLY, user: null, edited_at: '2026-12-09' }]) });
    assert.match(gone, /\(edited\)/);
    assert.match(gone, /Closed account/);
    assert.doesNotMatch(gone, /href="\/candidate\/2"|undefined|NaN/);
});

test('Forum: a long question shows its answers in pages with one total', async () => {
    const page = await topicPage({ replies: pageOf([REPLY], { total: 41, last_page: 3, links: [{ label: '2', url: '/forum/qa?page=2' }] }) });
    assert.match(page, /41 Answers/i);
    assert.match(page, /\?page=2/);
    assert.match(page, /id="answer-7"/);
});

test('Forum: the list works with a keyboard and offers "New Topic" to candidates only', async () => {
    const list = (auth) => html('Pages/Forum/Index.jsx', { auth, topics: pageOf([{ ...TOPIC.topic, user: null }]), categories: [{ id: 4, name: 'QA', slug: 'qa', topics_count: 1 }], topContributors: [], trendingTags: [], filters: { category: 4, filters: [] } });
    const page = await list(as(1, 'candidate'));
    assert.match(page, /New Topic/);
    assert.match(page, /<button[^>]*class="category-item active"[^>]*>[^<]*QA/);
    assert.match(page, /Closed account/);
    for (const role of ['company', 'super_admin']) assert.doesNotMatch(await list(as(1, role)), /New Topic/);
});

test('Forum: the question form has labels, tags before the button, and can change a question', async () => {
    const lists = { categories: [{ id: 4, name: 'QA' }], tags: [{ id: 1, name: 'qa-tag' }] };
    const page = await html('Pages/Forum/Create.jsx', lists);
    assert.match(page, /<label[^>]*for="topic-title"/);
    assert.match(page, /id="topic-title"/);
    assert.match(page, /aria-pressed="false"/);
    assert.ok(page.indexOf('qa-tag') < page.indexOf('Post Question'));
    assert.match(page, /form="topic-form"/);

    const edit = await html('Pages/Forum/Create.jsx', { ...lists, topic: { id: 5, slug: 'qa', title: 'Old title', body: '<p>x</p>', category_id: 4, tags: [1] } });
    assert.match(edit, /value="Old title"/);
    assert.match(edit, /Save changes/);
    assert.match(edit, /aria-pressed="true"/);
});

test('Forum: the moderation pages open with reported and hidden posts', async () => {
    const row = { id: 7, preview: 'QA preview', status: 'visible', ai_score: '3.00', reasons: ['QA spam'], pictures: ['/storage/forum-images/qa.png'], user: null, topic: { title: 'QA', slug: 'qa', status: 'open' }, created_at: '2026-12-01' };
    const answers = (auth) => html('Pages/Admin/Moderation.jsx', { auth, replies: pageOf([row, { ...row, id: 8, status: 'moderated', reasons: [] }]), reportedTopics: 2 });
    const queue = await answers({ user: { id: 1, roles: ['super_admin'], permissions: ['replies.delete'] } });
    assert.doesNotMatch(await answers(as(1, 'sub_admin')), />Delete</);
    for (const words of [/QA spam/, /<img src="\/storage\/forum-images\/qa.png"/, />Keep</, />Hide</, />Restore</, />Delete</, /2 reported questions/]) assert.match(queue, words);
    const list = (auth) => html('Pages/Admin/Topics.jsx', { auth, topics: pageOf([{ ...TOPIC.topic, reasons: ['QA rude'] }, { ...TOPIC.topic, id: 6, status: 'moderated', reasons: [] }, { ...TOPIC.topic, id: 8, is_pinned: true, status: 'closed', reasons: [] }]) });
    const topics = await list({ user: { id: 1, roles: ['super_admin'], permissions: ['topics.delete'] } });
    assert.doesNotMatch(await list(as(1, 'sub_admin')), />Delete</);
    for (const words of [/QA rude/, />Keep</, />Pin</, />Unpin</, />Close</, />Open</, />Hide</, />Restore</, />Delete</]) assert.match(topics, words);
});
