import { Head, Link } from '@inertiajs/react';
import MainLayout from '@/Layouts/MainLayout';

const STATUS = {
    applied:     ['Waiting for an answer', 'var(--text2)'],
    reviewing:   ['Under review', 'var(--cyan)'],
    shortlisted: ['Shortlisted', 'var(--cyan)'],
    interview:   ['Interview', 'var(--champagne)'],
    offered:     ['Offer made', 'var(--emerald)'],
    hired:       ['Hired', 'var(--emerald)'],
    rejected:    ['Not selected', 'var(--coral)'],
    withdrawn:   ['Withdrawn', 'var(--text3)'],
};

const day = date => new Date(date).toLocaleDateString('en-IN', { day: 'numeric', month: 'short', year: 'numeric' });

export default function Applications({ applications }) {
    return (
        <MainLayout>
            <Head title="My applications" />
            <div className="container" style={{ paddingTop: 36, paddingBottom: 80, maxWidth: 820 }}>
                <div className="profile-header">
                    <h1>My applications</h1>
                    <p>Every job you applied to, newest first.</p>
                </div>

                {applications.data.length === 0 && (
                    <div className="forum-empty">
                        <h3>No applications yet</h3>
                        <p>Jobs you apply to show up here with the company's answer.</p>
                        <Link href="/jobs" className="btn btn-primary" style={{ marginTop: 16 }}>Browse jobs</Link>
                    </div>
                )}

                {applications.data.map(({ id, title, slug, company, status, reason, applied_at, answered_at }) => {
                    const [label, color] = STATUS[status] ?? [status, 'var(--text2)'];
                    return (
                        <div key={id} className="pub-job-card">
                            <div style={{ minWidth: 0 }}>
                                {slug
                                    ? <Link href={`/jobs/${slug}`} className="pub-job-title">{title}</Link>
                                    : <span className="pub-job-title" style={{ color: 'var(--text3)' }}>{title}</span>}
                                <div className="pub-job-meta">
                                    <strong style={{ color }}>{label}</strong>
                                    {company && <span>🏢 {company}</span>}
                                    <span>Applied {day(applied_at)}</span>
                                    {answered_at && <span>First answer {day(answered_at)}</span>}
                                    {!slug && <span>Job removed</span>}
                                </div>
                                {status === 'rejected' && (
                                    <div style={{ marginTop: 12, fontSize: 14, color: 'var(--text2)', overflowWrap: 'anywhere' }}>
                                        <strong>Reason from the company</strong>
                                        <p style={{ marginTop: 4, whiteSpace: 'pre-line' }}>{reason || 'No reason was recorded.'}</p>
                                    </div>
                                )}
                            </div>
                        </div>
                    );
                })}

                {applications.last_page > 1 && (
                    <div className="forum-pagination">
                        {applications.prev_page_url && <Link href={applications.prev_page_url} className="page-btn">Previous</Link>}
                        <span className="page-btn active">{applications.current_page} of {applications.last_page}</span>
                        {applications.next_page_url && <Link href={applications.next_page_url} className="page-btn">Next</Link>}
                    </div>
                )}
            </div>
        </MainLayout>
    );
}
