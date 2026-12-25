import { Head, Link, usePage } from '@inertiajs/react';
import MainLayout from '@/Layouts/MainLayout';
import { FullFooter } from '@/Components/Footer';
import CountUp from '@/Components/CountUp';
import { formatAmount } from '@/lib/salary';

const range = (group, currency) => `${formatAmount(group.p25, currency)} – ${formatAmount(group.p75, currency)}`;

export default function SalariesIndex() {
    const { data } = usePage().props;

    const header = (
        <div style={{ marginBottom: 24 }}>
            <h1 style={{ marginBottom: 4 }}>💰 Salary transparency</h1>
            <p style={{ color: 'var(--text3)', fontSize: 14, margin: 0, maxWidth: 680 }}>
                Real compensation from <strong>verified hires</strong> on DevRank — confirmed by both the company and the
                candidate. Figures are rounded and cover a group of people, never with a name.
            </p>
        </div>
    );

    if (!data.available) {
        return (
            <MainLayout>
                <Head title="Salary transparency" />
                <div className="container" style={{ paddingTop: 32, paddingBottom: 80 }}>
                    {header}
                    <div className="dash-card" data-reveal style={{ textAlign: 'center', padding: '48px 24px' }}>
                        <div style={{ fontSize: 40, marginBottom: 12 }}>📊</div>
                        <h3 style={{ marginBottom: 8 }}>Not enough data yet</h3>
                        <p style={{ color: 'var(--text3)', fontSize: 14, maxWidth: 520, margin: '0 auto' }}>
                            We publish salary bands only once at least <strong>{data.min_sample}</strong> candidates have
                            confirmed a hire <em>and</em> chosen to share their salary, so that nobody can tell whose
                            salary is whose. {data.verified_count > 0
                                ? `${data.verified_count} hire${data.verified_count === 1 ? '' : 's'} verified so far.`
                                : ''}
                        </p>
                    </div>
                    <FullFooter />
                </div>
            </MainLayout>
        );
    }

    const cur = data.currency;

    return (
        <MainLayout>
            <Head title="Salary transparency" />
            <div className="container" style={{ paddingTop: 32, paddingBottom: 80 }}>
                {header}

                {/* Overall */}
                <div className="dash-card hover-lift" data-reveal style={{ marginBottom: 20 }}>
                    <div className="dash-card-header">
                        <h4>Overall — {cur}</h4>
                        <span style={{ fontSize: 13, color: 'var(--text3)' }}>
                            from <CountUp end={data.shared_count} /> people
                        </span>
                    </div>
                    <div className="grid-2" style={{ gap: 14, marginTop: 8 }}>
                        <Stat label="Median (annual)" value={formatAmount(data.overall.median, cur)} big color="var(--cyan)" />
                        <Stat label="Typical range (25th–75th)" value={data.overall.p25 ? range(data.overall, cur) : `Shown from ${data.range_sample} people`} color="var(--text)" />
                    </div>
                </div>

                <div className="grid-2" style={{ gap: 20 }}>
                    <Breakdown title="By experience level" rows={data.by_level} cur={cur} min={data.min_sample} />
                    <Breakdown title="By role" rows={data.by_role} cur={cur} min={data.min_sample} />
                </div>

                <p style={{ fontSize: 12, color: 'var(--text4)', marginTop: 20, maxWidth: 720 }}>
                    Monthly offers are annualised (× 12). Groups of fewer than {data.min_sample} people are hidden, and every
                    figure is rounded, to protect privacy. Are you hired through DevRank?{' '}
                    <Link href="/hires" className="link-underline">Confirm your hire</Link> and choose to contribute anonymously.
                </p>

                <FullFooter />
            </div>
        </MainLayout>
    );
}

function Breakdown({ title, rows, cur, min }) {
    return (
        <div className="dash-card hover-lift" data-reveal>
            <h4 style={{ marginBottom: 14 }}>{title}</h4>
            {rows && rows.length > 0 ? (
                <div style={{ display: 'flex', flexDirection: 'column', gap: 10 }}>
                    {rows.map((r, i) => (
                        <div key={i} style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: 12, paddingBottom: 10, borderBottom: i < rows.length - 1 ? '1px solid var(--border)' : 'none' }}>
                            <div style={{ minWidth: 0 }}>
                                <div style={{ fontSize: 14, fontWeight: 600, overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }}>{r.label}</div>
                                <div style={{ fontSize: 11, color: 'var(--text3)' }}>{`${r.count} people`}{r.p25 && ` · ${range(r, cur)}`}</div>
                            </div>
                            <div style={{ fontWeight: 800, color: 'var(--cyan)', whiteSpace: 'nowrap' }}>{formatAmount(r.median, cur)}</div>
                        </div>
                    ))}
                </div>
            ) : (
                <div style={{ fontSize: 13, color: 'var(--text3)', padding: '16px 0' }}>
                    No group has reached {min} people yet.
                </div>
            )}
        </div>
    );
}

function Stat({ label, value, sub, big, color }) {
    return (
        <div>
            <div style={{ fontSize: 11, fontWeight: 700, textTransform: 'uppercase', letterSpacing: '.06em', color: 'var(--text3)', marginBottom: 6 }}>{label}</div>
            <div style={{ fontSize: big ? '1.6rem' : '1.05rem', fontWeight: 800, color: color ?? 'var(--text)', letterSpacing: '-0.02em', lineHeight: 1.1 }}>{value}</div>
            {sub && <div style={{ fontSize: 11, color: 'var(--text3)', marginTop: 4 }}>{sub}</div>}
        </div>
    );
}
