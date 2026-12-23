import { Head, Link, router } from '@inertiajs/react';
import MainLayout from '@/Layouts/MainLayout';

export default function SavedSearches({ searches }) {
    return (
        <MainLayout>
            <Head title="Saved searches" />
            <div className="container" style={{ paddingTop: 36, paddingBottom: 80, maxWidth: 820 }}>
                <div className="profile-header" style={{ display: 'block' }}>
                    <h1>Saved searches</h1>
                    <p>We send you a notification when a new job matches one of these. Remove a search to stop its alerts.</p>
                </div>

                {searches.length === 0 && (
                    <div className="forum-empty">
                        <h3>No saved searches yet</h3>
                        <p>Set your filters on the job board, then choose “Save &amp; alert me”.</p>
                        <Link href="/jobs" className="btn btn-primary" style={{ marginTop: 16 }}>Browse jobs</Link>
                    </div>
                )}

                {searches.map(search => (
                    <div key={search.id} className="pub-job-card">
                        <div>
                            <Link href={search.url} className="pub-job-title">{search.name}</Link>
                            <div className="pub-job-meta">
                                <span>{search.summary}</span>
                                {!search.alerts && <span>Alerts off</span>}
                            </div>
                        </div>
                        <div className="pub-job-actions">
                            <button type="button" className="btn btn-ghost btn-sm pop-on-active"
                                aria-label={`Remove ${search.name} from saved searches`}
                                onClick={() => router.delete(`/candidate/saved-searches/${search.id}`, { preserveScroll: true })}>
                                Remove
                            </button>
                        </div>
                    </div>
                ))}
            </div>
        </MainLayout>
    );
}
