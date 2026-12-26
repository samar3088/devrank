import { Link, router, usePage } from '@inertiajs/react';
import AdminLayout from '@/Layouts/AdminLayout';
import CountUp from '@/Components/CountUp';
import { confirmDialog } from '@/lib/dialog';
import { AdminFilterBar, AdminPagination, ReportReasons, fmtDate } from '@/Pages/Admin/AdminShared';

export default function AdminModeration() {
    const { auth, replies, reportedTopics, filters } = usePage().props;
    const canDelete = auth.user?.permissions?.includes('replies.delete');

    async function action(id, act) {
        if (act === 'delete' && !await confirmDialog('Delete this answer? This cannot be undone.', { title: 'Delete answer', confirmText: 'Delete', danger: true })) return;
        router.post(`/admin/moderation/${id}`, { action: act }, { preserveScroll: true });
    }

    return (
        <AdminLayout title="Forum Moderation" stats={{ flagged_replies: replies.total + reportedTopics }}>
            <div className="admin-page-header" data-reveal="fade">
                <div>
                    <h1>Moderation Queue</h1>
                    <p><CountUp end={replies.total} /> reported or hidden answers</p>
                    {reportedTopics > 0 && (
                        <p><Link href="/admin/topics?status=reported" style={{ color: 'var(--cyan)' }}>{`${reportedTopics} reported question${reportedTopics === 1 ? '' : 's'}`}</Link></p>
                    )}
                </div>
            </div>

            <AdminFilterBar route="/admin/moderation" filters={filters} placeholder="Search answers..." />

            <div className="admin-table-wrap" data-reveal="fade">
                <table className="admin-table">
                    <thead><tr><th>Answer</th><th>Author</th><th>Question</th><th>Status</th><th>Posted</th><th>Actions</th></tr></thead>
                    <tbody>
                        {replies.data.length === 0 ? (
                            <tr><td colSpan={6} className="admin-empty">🎉 Moderation queue is clear.</td></tr>
                        ) : replies.data.map(reply => (
                            <tr key={reply.id}>
                                <td style={{ maxWidth: 280 }}>
                                    <div style={{ fontSize: 13, color: 'var(--text2)', overflow: 'hidden', display: '-webkit-box', WebkitLineClamp: 2, WebkitBoxOrient: 'vertical' }}>
                                        {reply.preview}
                                    </div>
                                    {reply.pictures?.map(src => (
                                        <a key={src} href={src} target="_blank" rel="noreferrer">
                                            <img src={src} alt="Picture in this answer" loading="lazy" style={{ maxHeight: 80, maxWidth: 160, marginTop: 6 }} />
                                        </a>
                                    ))}
                                    <ReportReasons reasons={reply.reasons} />
                                </td>
                                <td style={{ fontSize: 13 }}>{reply.user?.name ?? 'Closed account'}</td>
                                <td style={{ fontSize: 12, color: 'var(--text3)', maxWidth: 180 }}>
                                    {reply.topic ? (
                                        <a href={`/forum/${reply.topic.slug}`} target="_blank"
                                            style={{ color: 'var(--cyan)', textDecoration: 'none' }}>
                                            {reply.topic.title.slice(0, 40)}{reply.topic.title.length > 40 && '…'}
                                        </a>
                                    ) : 'Deleted question'}
                                </td>
                                <td>
                                    <span className={`admin-badge admin-badge-${reply.status === 'visible' ? 'green' : 'red'}`}>
                                        {reply.status === 'visible' ? 'shown' : 'hidden'}
                                    </span>
                                </td>
                                <td>{fmtDate(reply.created_at)}</td>
                                <td>
                                    <div style={{ display: 'flex', gap: 6 }}>
                                        <button onClick={() => action(reply.id, reply.status === 'visible' ? 'keep' : 'restore')} className="admin-action-btn green pop-on-active">{reply.status === 'visible' ? 'Keep' : 'Restore'}</button>
                                        {reply.status === 'visible' && <button onClick={() => action(reply.id, 'hide')} className="admin-action-btn amber pop-on-active">Hide</button>}
                                        {canDelete && <button onClick={() => action(reply.id, 'delete')} className="admin-action-btn red pop-on-active">Delete</button>}
                                    </div>
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
                <AdminPagination data={replies} />
            </div>
        </AdminLayout>
    );
}