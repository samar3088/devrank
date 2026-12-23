import { Head, Link, usePage, router } from '@inertiajs/react';
import { useState } from 'react';
import MainLayout from '@/Layouts/MainLayout';
import { FullFooter } from '@/Components/Footer';
import CountUp from '@/Components/CountUp';
import MultiSelect from '@/Components/MultiSelect';

export default function LeaderboardIndex() {
    const { candidates, tags, filters, aiEnabled } = usePage().props;
    const [search, setSearch] = useState(filters?.search || '');
    const selectedTags = filters?.tags || [];
    const firstPage = (candidates?.current_page ?? 1) === 1;
    const hasAny = !!(search || filters?.search || selectedTags.length > 0);

    function handleSearch(e) {
        e.preventDefault();
        router.get('/leaderboard', { search, tags: selectedTags }, {
            preserveState: true,
            replace: true,
        });
    }

    // Skills multi-select applies immediately (keeps the current search text).
    function applyTags(nextTags) {
        router.get('/leaderboard', { search: filters?.search, tags: nextTags }, {
            preserveState: true,
            replace: true,
        });
    }

    function clearAll() {
        setSearch('');
        router.get('/leaderboard', {}, {
            preserveState: true,
            replace: true,
        });
    }

    function getInitials(name) {
        if (!name) return '?';
        return name.split(' ').map(n => n[0]).join('').toUpperCase().slice(0, 2);
    }

    function getRankClass(rank) {
        if (rank === 1) return 'rank-1';
        if (rank === 2) return 'rank-2';
        if (rank === 3) return 'rank-3';
        return '';
    }

    function getRankBadgeClass(rank) {
        if (rank === 1) return 'gold';
        if (rank === 2) return 'silver';
        if (rank === 3) return 'bronze';
        return '';
    }

    const skillOptions = (tags || []).map(t => ({ value: t.slug, label: t.name }));

    return (
        <MainLayout>
            <Head title="Developer Leaderboard" />
            <div className="lb-container">
                {/* Hero */}
                <div className="lb-hero" data-reveal>
                    <div className="lb-hero-top">
                        <div>
                            <h1>Developer Leaderboard</h1>
                            <p>Ranked by points earned from forum answers, quizzes and interview reviews.</p>
                        </div>
                        <div className="lb-hero-stats">
                            <div className="lb-hero-stat">
                                <div className="stat-label">Total Ranked</div>
                                <div className="stat-value" style={{ fontSize: '1.5rem' }}><CountUp end={candidates?.total || 0} /></div>
                            </div>
                            <div className="lb-hero-stat">
                                <div className="stat-label">Updated</div>
                                <div className="stat-value" style={{ fontSize: '1.5rem' }}><span className="dr-live-dot"></span>Live</div>
                            </div>
                        </div>
                    </div>
                </div>

                {/* Table */}
                <div className="lb-table-wrap" data-reveal>
                    <div className="lb-controls">
                        <div className="lb-controls-left">
                            <MultiSelect
                                options={skillOptions}
                                selected={selectedTags}
                                onChange={applyTags}
                                placeholder="All skills"
                                searchPlaceholder="Filter skills…"
                            />
                            <form onSubmit={handleSearch} className="lb-search-form">
                                <input
                                    type="text"
                                    className="lb-search"
                                    placeholder="Search candidates…"
                                    value={search}
                                    onChange={e => setSearch(e.target.value)}
                                />
                                <button type="submit" className="btn-sm btn-primary-sm">Search</button>
                                {hasAny && (
                                    <button type="button" className="btn-sm btn-outline-sm" onClick={clearAll}>Clear</button>
                                )}
                            </form>
                        </div>
                        <span style={{ fontSize: '13px', color: 'var(--text3)' }}>
                            Showing {candidates?.from || 0}–{candidates?.to || 0} of {candidates?.total || 0}
                        </span>
                    </div>

                    <table className="lb-table">
                        <thead>
                            <tr>
                                <th>Rank</th>
                                <th>Candidate</th>
                                {aiEnabled && <th>Human Score</th>}
                                <th>Forum</th>
                                <th>Answers</th>
                                <th>Likes</th>
                                <th>Total Score</th>
                            </tr>
                        </thead>
                        <tbody data-reveal-stagger={firstPage ? '45' : undefined}>
                            {candidates?.data?.length === 0 && (
                                <tr>
                                    <td colSpan={aiEnabled ? 7 : 6} style={{ textAlign: 'center', padding: '40px', color: 'var(--text3)' }}>
                                        No candidates found matching your filters.
                                    </td>
                                </tr>
                            )}
                            {candidates?.data?.map(candidate => (
                                <tr key={candidate.id} className={getRankClass(candidate.rank)} data-reveal={firstPage ? '' : undefined}>
                                    <td>
                                        <div className={`rank-badge ${getRankBadgeClass(candidate.rank)}`}>
                                            #{candidate.rank}
                                        </div>
                                    </td>
                                    <td>
                                        <div className="lb-user-cell">
                                            <div className="home-avatar">{candidate.masked ? '🕶' : getInitials(candidate.name)}</div>
                                            <div>
                                                <span className="lb-user-name">
                                                    {candidate.name}
                                                    {candidate.masked && <span title="Anonymous — this candidate is evaluated on merit until they accept your interest" style={{ marginLeft: 6, fontSize: 11, color: 'var(--text3)' }}>anonymous</span>}
                                                </span>
                                                <div className="lb-user-meta">{candidate.masked ? 'Identity hidden' : `${candidate.location ? `${candidate.location} · ` : ''}${candidate.years_of_experience || '—'} yrs`}</div>
                                            </div>
                                        </div>
                                    </td>
                                    {aiEnabled && (
                                        <td>
                                            <div className="human-score">
                                                <div className="hs-bar"><div className="hs-fill bar-grow" data-reveal="none" style={{ '--bar-w': `${candidate.human_score || 0}%` }}></div></div>
                                                {candidate.human_score || 0}%
                                            </div>
                                        </td>
                                    )}
                                    <td className="mono">{candidate.topics_count || 0}</td>
                                    <td className="mono">{candidate.replies_count || 0}</td>
                                    <td className="mono">{candidate.likes_received || 0}</td>
                                    <td>
                                        <strong className="score-total">{candidate.total_rank_score?.toLocaleString() || 0}</strong>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>

                    {/* Pagination */}
                    {candidates?.last_page > 1 && (
                        <div className="forum-pagination" style={{ padding: '20px' }}>
                            {candidates.links.map((link, i) => (
                                <Link
                                    key={i}
                                    href={link.url || '#'}
                                    className={`page-btn ${link.active ? 'active' : ''} ${!link.url ? 'disabled' : ''}`}
                                    dangerouslySetInnerHTML={{ __html: link.label }}
                                />
                            ))}
                        </div>
                    )}
                </div>

                <FullFooter />
            </div>
        </MainLayout>
    );
}
