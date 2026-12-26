import { Head, Link, usePage, useForm, router } from '@inertiajs/react';
import { useState, lazy, Suspense } from 'react';
import MainLayout from '@/Layouts/MainLayout';
import LoadingButton from '@/Components/LoadingButton';
import { FullFooter } from '@/Components/Footer';
import { confirmDialog, promptDialog, toast, copyToClipboard } from '@/lib/dialog';

const RichTextEditor = lazy(() => import('@/Components/RichTextEditor'));
const editorFallback = <div style={{ padding: 16, color: 'var(--text3)', border: '1px solid var(--border2)', borderRadius: 'var(--r-lg)' }}>Loading editor…</div>;

/** The author's name, linked to the profile while the account exists. */
function Author({ id, user, style }) {
    return user
        ? <Link href={`/candidate/${id}`} style={{ textDecoration: 'none', fontWeight: 600, ...style }}>{user.name}</Link>
        : <span style={{ fontWeight: 600 }}>Closed account</span>;
}

/** Tells the admins about a question or an answer. */
function ReportButton({ url }) {
    async function report() {
        const reason = await promptDialog('What is wrong with it? Only the admins see this.', '', { title: 'Report', placeholder: 'For example: spam, rude, not a real answer', confirmText: 'Send' });
        if (reason === null) return;
        if (!reason.trim()) return toast('Please say what is wrong with it.', 'error');
        router.post(url, { reason: reason.trim().slice(0, 500) }, { preserveScroll: true, onSuccess: () => toast('Thank you. An admin will look at it.') });
    }

    return <button type="button" className="forum-small-btn" onClick={report}>Report</button>;
}

export default function ForumTopic() {
    const { topic, replies, canDelete, auth, flash } = usePage().props;
    const user       = auth?.user;
    const isGuest    = !user;
    const isCandidate = user?.roles?.includes('candidate');
    const isCompany  = user?.roles?.includes('company');
    const isAdmin    = !!user && !isCandidate && !isCompany;
    const isTopicOwner = user?.id === topic.user_id;

    const replyForm = useForm({ body: '' });

    function submitReply(e) {
        e.preventDefault();
        replyForm.post(`/forum/${topic.id}/reply`, {
            onSuccess: () => replyForm.reset(),
            preserveScroll: true,
        });
    }

    async function deleteTopic() {
        if (!await confirmDialog('Delete this topic? This cannot be undone.', { title: 'Delete topic', confirmText: 'Delete', danger: true })) return;
        router.delete(`/forum/${topic.id}`, { preserveScroll: false });
    }

    function copyLink() {
        copyToClipboard(window.location.href).then(
            () => toast('Link copied', 'success'),
            () => toast('Could not copy link', 'error'),
        );
    }

    function getInitials(name) {
        if (!name) return '?';
        return name.split(' ').map(n => n[0]).join('').toUpperCase().slice(0, 2);
    }

    function formatDate(d) {
        return new Date(d).toLocaleDateString('en-IN', { day: 'numeric', month: 'short', year: 'numeric' });
    }

    return (
        <MainLayout>
            <Head title={topic.title} />
            <div className="profile-container">

                {/* Flash */}
                {flash?.error && (
                    <div role="alert" className="flash-error">
                        {flash.error}
                    </div>
                )}
                {flash?.success && (
                    <div style={{ background: 'color-mix(in srgb, var(--emerald) 10%, transparent)', border: '1px solid color-mix(in srgb, var(--emerald) 30%, transparent)', borderRadius: 'var(--r)', padding: '12px 16px', marginBottom: 20, fontSize: 13, color: 'var(--emerald)' }}>
                        {flash.success}
                    </div>
                )}

                {/* Breadcrumb */}
                <div style={{ fontSize: 13, color: 'var(--text3)', marginBottom: 20 }}>
                    <Link href="/forum" style={{ color: 'var(--text3)', textDecoration: 'none' }}>Forum</Link>
                    {topic.category && <> › <Link href={`/forum?category=${topic.category.slug}`} style={{ color: 'var(--text3)', textDecoration: 'none' }}>{topic.category.name}</Link></>}
                    {' '} › <span style={{ color: 'var(--text2)' }}>{topic.title.slice(0, 50)}{topic.title.length > 50 ? '…' : ''}</span>
                </div>

                <div className="topic-layout">
                    {/* ── Main Column ───────────────────────────────────── */}
                    <div>
                        {/* Topic Header */}
                        <div className="topic-header-card" data-reveal>
                            <div style={{ display: 'flex', alignItems: 'flex-start', justifyContent: 'space-between', gap: 12, flexWrap: 'wrap', marginBottom: 12 }}>
                                <h1 className="topic-title">{topic.title}</h1>
                                <div style={{ display: 'flex', gap: 8, flexShrink: 0, alignItems: 'center' }}>
                                    {topic.status === 'moderated' && <span className="admin-badge admin-badge-red">hidden, only admins see this</span>}
                                    {isTopicOwner && isCandidate && <Link href={`/forum/${topic.id}/edit`} className="forum-small-btn">Edit</Link>}
                                    {canDelete && <button type="button" className="forum-small-btn danger" onClick={deleteTopic}>Delete Topic</button>}
                                    {isAdmin && <Link href={`/admin/topics?search=${encodeURIComponent(topic.title)}`} className="forum-small-btn">Manage question</Link>}
                                    {user && !isAdmin && !isTopicOwner && <ReportButton url={`/forum/${topic.id}/report`} />}
                                </div>
                            </div>

                            {/* Meta row */}
                            <div style={{ display: 'flex', alignItems: 'center', flexWrap: 'wrap', gap: 14, marginBottom: 16, fontSize: 13, color: 'var(--text3)' }}>
                                <span>
                                    <Author id={topic.user_id} user={topic.user} style={{ color: 'var(--violet-bright)' }} />
                                </span>
                                <span>📅 {formatDate(topic.created_at)}{topic.edited_at && ' (edited)'}</span>
                                <span>👁 {topic.views_count?.toLocaleString()} views</span>
                                <span>💬 {replies.total} {replies.total === 1 ? 'answer' : 'answers'}</span>
                                {topic.is_pinned && <span className="badge badge-amber">📌 Pinned</span>}
                                {topic.is_hot   && <span className="badge badge-cyan">🔥 Hot</span>}
                                {topic.status === 'closed' && <span className="badge" style={{ background: 'color-mix(in srgb, var(--text3) 15%, transparent)', color: 'var(--text3)' }}>🔒 Closed</span>}
                            </div>

                            {/* Tags */}
                            {topic.tags?.length > 0 && (
                                <div style={{ display: 'flex', gap: 6, flexWrap: 'wrap', marginBottom: 16 }}>
                                    {topic.tags.map(tag => (
                                        <Link key={tag.id} href={`/forum?tag=${tag.slug}`} className="tag" style={{ textDecoration: 'none' }}>{tag.name}</Link>
                                    ))}
                                </div>
                            )}

                            {/* Body (server-sanitised HTML) */}
                            <div
                                className="topic-body rich-content"
                                style={{ lineHeight: 1.8, fontSize: 15 }}
                                dangerouslySetInnerHTML={{ __html: topic.body }}
                            />
                        </div>

                        {/* ── Answers ───────────────────────────────────── */}
                        <div style={{ marginBottom: 8, fontSize: 13, fontWeight: 700, textTransform: 'uppercase', letterSpacing: '.08em', color: 'var(--text3)' }}>
                            {replies.total} {replies.total === 1 ? 'Answer' : 'Answers'}
                        </div>

                        <div data-reveal-stagger="60">
                            {replies.data.map(reply => (
                                <ReplyCard
                                    key={reply.id}
                                    reply={reply}
                                    topic={topic}
                                    authUser={user}
                                    isCandidate={isCandidate}
                                    isCompany={isCompany}
                                    isAdmin={isAdmin}
                                    isTopicOwner={isTopicOwner}
                                    getInitials={getInitials}
                                    formatDate={formatDate}
                                />
                            ))}
                        </div>

                        {replies.last_page > 1 && (
                            <div className="forum-pagination">
                                {replies.links.map((link, i) => (
                                    <Link
                                        key={i}
                                        href={link.url || '#'}
                                        className={`page-btn ${link.active ? 'active' : ''} ${!link.url ? 'disabled' : ''}`}
                                        dangerouslySetInnerHTML={{ __html: link.label }}
                                    />
                                ))}
                            </div>
                        )}

                        {/* ── Reply Form ────────────────────────────────── */}
                        {isGuest && (
                            <div className="login-prompt">
                                <p>Join DevRank to post your answer and build your rank.</p>
                                <Link href="/account" className="btn btn-primary">Login / Register</Link>
                            </div>
                        )}

                        {isCompany && (
                            <div className="login-prompt">
                                <p style={{ color: 'var(--text3)' }}>🔒 Company accounts cannot post forum answers.</p>
                            </div>
                        )}

                        {isCandidate && topic.status === 'open' && (
                            <div className="answer-form-card" style={{ marginTop: 32 }}>
                                <h3 style={{ marginBottom: 16 }}>Your Answer</h3>
                                <form onSubmit={submitReply}>
                                    <Suspense fallback={editorFallback}>
                                        <RichTextEditor
                                            value={replyForm.data.body}
                                            onChange={html => replyForm.setData('body', html)}
                                            placeholder="Write a detailed, helpful answer. Explain your reasoning and include code examples or images if relevant."
                                        />
                                    </Suspense>
                                    {replyForm.errors.body && <div className="form-error" style={{ marginTop: 6 }}>{replyForm.errors.body}</div>}
                                    <div style={{ display: 'flex', gap: 10, marginTop: 12, alignItems: 'center' }}>
                                        <LoadingButton type="submit" className="btn btn-primary pop-on-active" loading={replyForm.processing}>
                                            Post Answer
                                        </LoadingButton>
                                        <span style={{ fontSize: 12, color: 'var(--text3)' }}>Min 10 characters</span>
                                    </div>
                                </form>
                            </div>
                        )}

                        {isCandidate && topic.status === 'closed' && (
                            <div style={{ textAlign: 'center', padding: 32, color: 'var(--text3)', fontSize: 14 }}>
                                🔒 This topic is closed — no new answers.
                            </div>
                        )}
                    </div>

                    {/* ── Sidebar ───────────────────────────────────────── */}
                    <div style={{ position: 'sticky', top: 'calc(var(--nav-h) + 24px)' }}>

                        {/* Stats card */}
                        <div className="profile-sidebar-card">
                            <h4 style={{ marginBottom: 14 }}>Topic Stats</h4>
                            <div style={{ display: 'flex', flexDirection: 'column', gap: 10, fontSize: 14 }}>
                                <div style={{ display: 'flex', justifyContent: 'space-between' }}>
                                    <span style={{ color: 'var(--text3)' }}>Answers</span>
                                    <strong>{replies.total}</strong>
                                </div>
                                <div style={{ display: 'flex', justifyContent: 'space-between' }}>
                                    <span style={{ color: 'var(--text3)' }}>Views</span>
                                    <strong>{topic.views_count?.toLocaleString()}</strong>
                                </div>
                                <div style={{ display: 'flex', justifyContent: 'space-between' }}>
                                    <span style={{ color: 'var(--text3)' }}>Asked</span>
                                    <strong>{formatDate(topic.created_at)}</strong>
                                </div>
                                <div style={{ display: 'flex', justifyContent: 'space-between' }}>
                                    <span style={{ color: 'var(--text3)' }}>Category</span>
                                    <strong style={{ color: 'var(--cyan)' }}>{topic.category?.name}</strong>
                                </div>
                            </div>
                        </div>

                        {/* Share card */}
                        <div className="profile-sidebar-card">
                            <h4 style={{ marginBottom: 14 }}>Share</h4>
                            <div className="share-buttons">
                                <button className="share-btn" onClick={copyLink}>
                                    🔗 Copy Link
                                </button>
                                <a
                                    className="share-btn"
                                    style={{ display: 'flex', alignItems: 'center', justifyContent: 'center', textDecoration: 'none' }}
                                    href={`https://twitter.com/intent/tweet?text=${encodeURIComponent(topic.title)}&url=${encodeURIComponent(window.location.href)}`}
                                    target="_blank"
                                    rel="noreferrer"
                                >
                                    𝕏 Share on X
                                </a>
                                <a
                                    className="share-btn"
                                    style={{ display: 'flex', alignItems: 'center', justifyContent: 'center', textDecoration: 'none' }}
                                    href={`https://www.linkedin.com/sharing/share-offsite/?url=${encodeURIComponent(window.location.href)}`}
                                    target="_blank"
                                    rel="noreferrer"
                                >
                                    in Share on LinkedIn
                                </a>
                            </div>
                        </div>

                        {/* Tags card */}
                        {topic.tags?.length > 0 && (
                            <div className="profile-sidebar-card">
                                <h4 style={{ marginBottom: 12 }}>Tags</h4>
                                <div style={{ display: 'flex', flexWrap: 'wrap', gap: 6 }}>
                                    {topic.tags.map(tag => (
                                        <Link key={tag.id} href={`/forum?tag=${tag.slug}`} className="tag" style={{ textDecoration: 'none' }}>
                                            {tag.name}
                                        </Link>
                                    ))}
                                </div>
                            </div>
                        )}
                    </div>
                </div>

            </div>
            <FullFooter />
        </MainLayout>
    );
}

/* ── Reply Card ─────────────────────────────────────────────────── */
function ReplyCard({ reply, topic, authUser, isCandidate, isCompany, isAdmin, isTopicOwner, getInitials, formatDate }) {
    const [editing, setEditing]  = useState(false);
    const [busy, setBusy] = useState(false);   // one press at a time
    const isOwner = authUser?.id === reply.user_id;

    const editForm = useForm({ body: reply.body });

    function submitEdit(e) {
        e.preventDefault();
        editForm.put(`/forum/reply/${reply.id}`, {
            onSuccess: () => setEditing(false),
            preserveScroll: true,
        });
    }

    async function deleteReply() {
        if (!await confirmDialog('Delete this answer?', { title: 'Delete answer', confirmText: 'Delete', danger: true })) return;
        router.delete(`/forum/reply/${reply.id}`, { preserveScroll: true });
    }

    function toggleLike() {
        send(`/forum/reply/${reply.id}/like`);
    }

    function acceptAnswer() {
        send(`/forum/${topic.id}/accept/${reply.id}`);
    }

    async function hideAnswer() {
        if (!await confirmDialog('Hide this answer? Its points are taken back until you restore it.', { title: 'Hide answer', confirmText: 'Hide', danger: true })) return;
        send(`/admin/moderation/${reply.id}`, { action: 'hide' });
    }

    function send(url, data = {}) {
        setBusy(true);
        router.post(url, data, { preserveScroll: true, onFinish: () => setBusy(false) });
    }

    return (
        <div id={`answer-${reply.id}`} className={`answer-card hover-lift${reply.is_accepted ? ' answer-accepted' : ''}`} data-reveal="fade" style={{ marginBottom: 16 }}>

            {reply.is_accepted && (
                <div style={{ display: 'flex', alignItems: 'center', gap: 6, color: 'var(--emerald)', fontSize: 13, fontWeight: 700, marginBottom: 12 }}>
                    ✅ Accepted Answer
                </div>
            )}

            {/* Author row */}
            <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', marginBottom: 14, flexWrap: 'wrap', gap: 8 }}>
                <div style={{ display: 'flex', alignItems: 'center', gap: 10 }}>
                    <div style={{ width: 36, height: 36, borderRadius: '50%', background: 'var(--surface2)', border: '1px solid var(--border)', display: 'flex', alignItems: 'center', justifyContent: 'center', fontSize: 12, fontWeight: 700, color: 'var(--violet-bright)', flexShrink: 0 }}>
                        {getInitials(reply.user?.name)}
                    </div>
                    <div>
                        <Author id={reply.user_id} user={reply.user} style={{ fontSize: 14, color: 'var(--text)' }} />
                        <div style={{ fontSize: 11, color: 'var(--text3)' }}>
                            {reply.user && `${reply.user.total_rank_score?.toLocaleString()} pts · `}{formatDate(reply.created_at)}
                            {reply.edited_at && <span style={{ marginLeft: 6 }}>(edited)</span>}
                        </div>
                    </div>
                </div>

                {/* Actions */}
                <div style={{ display: 'flex', alignItems: 'center', gap: 8 }}>
                    {isOwner && !editing && (
                        <>
                            <button type="button" className="forum-small-btn" onClick={() => setEditing(true)}>Edit</button>
                            <button type="button" className="forum-small-btn danger" onClick={deleteReply}>Delete</button>
                        </>
                    )}
                    {isAdmin && <button type="button" className="forum-small-btn danger" disabled={busy} onClick={hideAnswer}>Hide</button>}
                    {authUser && !isAdmin && !isOwner && <ReportButton url={`/forum/reply/${reply.id}/report`} />}
                    {/* Accept button: only topic owner (candidate) can accept, not on their own reply */}
                    {isTopicOwner && !isOwner && isCandidate && (
                        <button
                            onClick={acceptAnswer}
                            disabled={busy}
                            style={{
                                background: reply.is_accepted ? 'color-mix(in srgb, var(--emerald) 15%, transparent)' : 'none',
                                border: `1px solid ${reply.is_accepted ? 'var(--emerald)' : 'var(--border)'}`,
                                color: reply.is_accepted ? 'var(--emerald)' : 'var(--text3)',
                                borderRadius: 'var(--r)',
                                padding: '4px 10px',
                                fontSize: 12,
                                cursor: 'pointer',
                            }}
                        >
                            {reply.is_accepted ? '✅ Accepted' : '✓ Accept'}
                        </button>
                    )}
                </div>
            </div>

            {/* Body or edit form */}
            {editing ? (
                <form onSubmit={submitEdit}>
                    <div style={{ marginBottom: 10 }}>
                        <Suspense fallback={editorFallback}>
                            <RichTextEditor
                                value={editForm.data.body}
                                onChange={html => editForm.setData('body', html)}
                                placeholder="Edit your answer…"
                            />
                        </Suspense>
                    </div>
                    {editForm.errors.body && <div className="form-error" style={{ marginBottom: 8 }}>{editForm.errors.body}</div>}
                    <div style={{ display: 'flex', gap: 8 }}>
                        <LoadingButton type="submit" className="btn btn-primary btn-sm" loading={editForm.processing}>
                            Save
                        </LoadingButton>
                        <button type="button" className="btn btn-ghost btn-sm" onClick={() => { setEditing(false); editForm.reset(); }}>
                            Cancel
                        </button>
                    </div>
                </form>
            ) : (
                <div
                    className="answer-body rich-content"
                    style={{ lineHeight: 1.8, fontSize: 14 }}
                    dangerouslySetInnerHTML={{ __html: reply.body }}
                />
            )}

            {/* Like button */}
            {!editing && (
                <div style={{ marginTop: 16, paddingTop: 12, borderTop: '1px solid var(--border)', display: 'flex', alignItems: 'center', gap: 12 }}>
                    <button
                        onClick={toggleLike}
                        disabled={!isCandidate || busy}
                        aria-pressed={!!reply.is_liked}
                        aria-label={`Like this answer, ${reply.likes_count} likes`}
                        className="pop-on-active"
                        style={{
                            display: 'flex',
                            alignItems: 'center',
                            gap: 6,
                            background: reply.is_liked ? 'color-mix(in srgb, var(--violet) 15%, transparent)' : 'none',
                            border: `1px solid ${reply.is_liked ? 'var(--violet-bright)' : 'var(--border)'}`,
                            color: reply.is_liked ? 'var(--violet-bright)' : 'var(--text3)',
                            borderRadius: 'var(--r)',
                            padding: '6px 14px',
                            fontSize: 13,
                            fontWeight: 600,
                            cursor: isCandidate ? 'pointer' : 'default',
                            transition: 'all 0.15s',
                        }}
                        title={!isCandidate ? 'Only candidates can like answers' : ''}
                    >
                        ▲ {reply.likes_count}
                    </button>
                    {isCompany && (
                        <span style={{ fontSize: 12, color: 'var(--text3)' }}>Companies cannot like answers</span>
                    )}
                </div>
            )}
        </div>
    );
}
