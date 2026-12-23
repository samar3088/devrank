import { Head, Link, router } from '@inertiajs/react';
import MainLayout from '@/Layouts/MainLayout';

export default function SavedJobs({ jobs }) {
    return (
        <MainLayout>
            <Head title="Saved jobs" />
            <div className="container" style={{ paddingTop: 36, paddingBottom: 80, maxWidth: 820 }}>
                <div className="profile-header">
                    <h1>Saved jobs</h1>
                    <p>Jobs you bookmarked, newest first.</p>
                </div>

                {jobs.data.length === 0 && (
                    <div className="forum-empty">
                        <h3>No saved jobs yet</h3>
                        <p>Use the Save button on any job to keep it here.</p>
                        <Link href="/jobs" className="btn btn-primary" style={{ marginTop: 16 }}>Browse jobs</Link>
                    </div>
                )}

                {jobs.data.map(job => (
                    <div key={job.id} className="pub-job-card">
                        <div>
                            {job.open
                                ? <Link href={`/jobs/${job.slug}`} className="pub-job-title">{job.title}</Link>
                                : <span className="pub-job-title" style={{ color: 'var(--text3)' }}>{job.title}</span>}
                            <div className="pub-job-meta">
                                <span>🏢 {job.company}</span>
                                <span>📍 {job.location}</span>
                                <span>⏱ {job.job_type}</span>
                                {!job.open && <span style={{ color: 'var(--coral)' }}>No longer open</span>}
                            </div>
                        </div>
                        <div className="pub-job-actions">
                            <button type="button" className="btn btn-ghost btn-sm pop-on-active"
                                aria-label={`Remove ${job.title} from saved jobs`}
                                onClick={() => router.delete(`/jobs/${job.id}/save`, { preserveScroll: true })}>
                                Remove
                            </button>
                        </div>
                    </div>
                ))}

                {jobs.last_page > 1 && (
                    <div className="forum-pagination">
                        {jobs.prev_page_url && <Link href={jobs.prev_page_url} className="page-btn">Previous</Link>}
                        <span className="page-btn active">{jobs.current_page} of {jobs.last_page}</span>
                        {jobs.next_page_url && <Link href={jobs.next_page_url} className="page-btn">Next</Link>}
                    </div>
                )}
            </div>
        </MainLayout>
    );
}
