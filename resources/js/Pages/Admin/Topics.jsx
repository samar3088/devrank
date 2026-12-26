import { router, usePage } from '@inertiajs/react';
import AdminLayout from '@/Layouts/AdminLayout';
import CountUp from '@/Components/CountUp';
import { confirmDialog } from '@/lib/dialog';
import { AdminFilterBar, AdminPagination, ReportReasons, fmtDate } from '@/Pages/Admin/AdminShared';

export default function AdminTopics() {
    const { auth, topics, filters, stats } = usePage().props;
    async function action(topic, act) {
        const ask = {
            hide:   'Hide this question and its answers from the forum? You can restore it later.',
            delete: 'Delete this question and its answers? This cannot be undone.',
        }[act];
        if (ask && !await confirmDialog(ask, { title: act === 'hide' ? 'Hide question' : 'Delete question', confirmText: act === 'hide' ? 'Hide' : 'Delete', danger: true })) return;
        router.post(`/admin/topics/${topic.id}`, { action: act }, { preserveScroll: true });
    }

    /** The buttons that make sense for a question as it is now. */
    function buttons({ status, is_pinned, reasons }) {
        const remove = auth.user?.permissions?.includes('topics.delete') ? [['delete', 'Delete', 'red']] : [];
        if (status === 'moderated') return [['restore', 'Restore', 'green'], ...remove];
        return [
            ...(reasons.length ? [['keep', 'Keep', 'green']] : []),
            is_pinned ? ['unpin', 'Unpin', ''] : ['pin', 'Pin', ''],
            status === 'closed' ? ['open', 'Open', ''] : ['close', 'Close', ''],
            ['hide', 'Hide', 'amber'],
            ...remove,
        ];
    }

    const statusColor = { open: 'green', closed: 'gray', moderated: 'red' };

    return (
        <AdminLayout title="Forum Topics" stats={stats}>
            <div className="admin-page-header" data-reveal="fade">
                <div><h1>Forum Topics</h1><p><CountUp end={topics.total} /> total topics</p></div>
            </div>

            <AdminFilterBar route="/admin/topics" filters={filters} placeholder="Search topics..."
                selectName="status" selectOptions={[
                    { value: 'open',      label: 'Open' },
                    { value: 'closed',    label: 'Closed' },
                    { value: 'moderated', label: 'Hidden' },
                    { value: 'reported',  label: 'Reported' },
                ]} />

            <div className="admin-table-wrap" data-reveal="fade">
                <table className="admin-table">
                    <thead><tr><th>Topic</th><th>Category</th><th>Author</th><th>Replies</th><th>Views</th><th>Posted</th><th>Status</th><th>Actions</th></tr></thead>
                    <tbody>
                        {topics.data.length === 0 ? (
                            <tr><td colSpan={8} className="admin-empty">No topics found.</td></tr>
                        ) : topics.data.map(topic => (
                            <tr key={topic.id}>
                                <td>
                                    <a href={`/forum/${topic.slug}`} target="_blank"
                                        style={{ fontWeight: 600, color: 'var(--text)', textDecoration: 'none' }}>
                                        {topic.title.slice(0, 60)}{topic.title.length > 60 ? '…' : ''}
                                    </a>
                                    {topic.is_pinned && <span style={{ marginLeft: 6, fontSize: 11, color: 'var(--champagne)' }}>📌</span>}
                                    <ReportReasons reasons={topic.reasons} />
                                </td>
                                <td style={{ fontSize: 12, color: 'var(--text3)' }}>{topic.category?.name}</td>
                                <td style={{ fontSize: 13 }}>{topic.user?.name ?? 'Closed account'}</td>
                                <td>{topic.replies_count}</td>
                                <td>{topic.views_count?.toLocaleString()}</td>
                                <td>{fmtDate(topic.created_at)}</td>
                                <td>
                                    <span className={`admin-badge admin-badge-${statusColor[topic.status] || 'gray'}`}>
                                        {topic.status === 'moderated' ? 'hidden' : topic.status}
                                    </span>
                                </td>
                                <td>
                                    <div style={{ display: 'flex', gap: 6, flexWrap: 'wrap' }}>
                                        {buttons(topic).map(([act, label, color]) => (
                                            <button key={act} onClick={() => action(topic, act)} className={`admin-action-btn ${color} pop-on-active`}>{label}</button>
                                        ))}
                                    </div>
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
                <AdminPagination data={topics} />
            </div>
        </AdminLayout>
    );
}