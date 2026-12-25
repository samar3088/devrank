import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import CompanyLayout from '@/Layouts/CompanyLayout';
import CountUp from '@/Components/CountUp';
import { toast } from '@/lib/dialog';
import { CURRENCIES } from '@/lib/jobOptions';

const STATUS_LABELS = {
    applied: 'Applied',
    reviewing: 'Reviewing',
    shortlisted: 'Shortlisted',
    interview: 'Interview',
    offered: 'Offered',
    hired: 'Hired',
    rejected: 'Rejected',
    withdrawn: 'Withdrawn',
};

const HIRE_BADGE = {
    pending:  { label: '🎉 Hired · awaiting candidate', color: 'var(--champagne)' },
    verified: { label: '✓ Hire verified', color: 'var(--emerald, #10b981)' },
    declined: { label: '↩ Hire declined', color: 'var(--text3)' },
};

export default function Applicants() {
    const { job, applicants, statuses, slaDays, closeDays, slaOverdue, awaitingCount } = usePage().props;

    const header = (
        <div className="dash-header">
            <div className="dash-header-left">
                <h1 style={{ fontSize: '2rem' }}>Applicants</h1>
                <p>
                    <Link href="/company/jobs" className="link-underline">My Jobs</Link>
                    {' · '}{job.title} · <span style={{ textTransform: 'capitalize' }}>{job.status}</span>
                </p>
            </div>
            <div className="dash-header-actions">
                <Link href={`/company/jobs/${job.id}/edit`} className="btn-sm btn-outline-sm pop-on-active">Edit Job</Link>
                {job.status === 'active' && <Link href={`/jobs/${job.slug}`} className="btn-sm btn-primary-sm pop-on-active">View Public Post</Link>}
            </div>
        </div>
    );

    return (
        <CompanyLayout fullWidthHeader={header}>
            <Head title={`Applicants · ${job.title}`} />

            <div className="dash-card" data-reveal>
                <div className="dash-card-header">
                    <h4><CountUp end={applicants.total} /> {applicants.total === 1 ? 'Applicant' : 'Applicants'}</h4>
                    <span style={{ fontSize: 13, color: 'var(--text3)' }}>Move candidates through your hiring pipeline</span>
                </div>

                {(awaitingCount > 0 || job.closed_for_silence_at) && (
                    <div
                        data-reveal="fade"
                        style={{
                            display: 'flex', alignItems: 'center', gap: 10, flexWrap: 'wrap',
                            margin: '4px 0 16px', padding: '10px 14px', borderRadius: 10,
                            fontSize: 13, lineHeight: 1.5,
                            background: slaOverdue > 0 ? 'rgba(239,68,68,.08)' : 'rgba(245,158,11,.08)',
                            border: `1px solid ${slaOverdue > 0 ? 'rgba(239,68,68,.25)' : 'rgba(245,158,11,.25)'}`,
                            color: 'var(--text2)',
                        }}
                    >
                        <span>{slaOverdue > 0 ? '⏰' : '📥'}</span>
                        <span>
                            {awaitingCount > 0 && <><strong>{awaitingCount}</strong> awaiting a first response.</>}
                            {slaOverdue > 0 && (
                                <> <strong style={{ color: 'var(--rose, #ef4444)' }}>{slaOverdue}</strong> past your{' '}
                                {slaDays}-day response SLA — unanswered applicants lower your <strong>trust score</strong>.</>
                            )}
                            {slaOverdue === 0 && awaitingCount > 0 && <> Respond within {slaDays} days to protect your trust score.</>}
                            {awaitingCount > 0 && job.status === 'active' && <> A job closes by itself after {closeDays} days without an answer.</>}
                            {job.closed_for_silence_at && <> This job was closed because applicants were left waiting. {awaitingCount > 0 ? 'Answer them all, then set it to Active on the Edit page.' : 'Everyone has an answer now, so you can set it to Active on the Edit page.'}</>}
                        </span>
                    </div>
                )}

                {applicants.data.length > 0 ? (
                    <>
                        <div data-reveal-stagger="55">
                            {applicants.data.map((a) => (
                                // A new status starts the row afresh, so no half-filled box of the old one stays open.
                                <ApplicantRow key={`${a.id}-${a.status}`} a={a} statuses={statuses} currency={job.salary_currency} />
                            ))}
                        </div>
                        <Pager links={applicants.links} />
                    </>
                ) : (
                    <div className="dash-empty">
                        No applications yet. Once candidates apply to <strong>{job.title}</strong>, they’ll appear here.
                    </div>
                )}
            </div>
        </CompanyLayout>
    );
}

function Pager({ links }) {
    // Laravel paginator links: [{url, label, active}, ...]. Hide when single page.
    if (!links || links.length <= 3) return null;
    return (
        <div style={{ display: 'flex', gap: 6, flexWrap: 'wrap', justifyContent: 'center', marginTop: 18 }}>
            {links.map((l, i) => (
                l.url ? (
                    <Link
                        key={i}
                        href={l.url}
                        preserveScroll
                        className={`btn-sm ${l.active ? 'btn-primary-sm' : 'btn-outline-sm'} pop-on-active`}
                        dangerouslySetInnerHTML={{ __html: l.label }}
                    />
                ) : (
                    <span key={i} style={{ padding: '6px 10px', fontSize: 13, color: 'var(--text4)' }} dangerouslySetInnerHTML={{ __html: l.label }} />
                )
            ))}
        </div>
    );
}

function ApplicantRow({ a, statuses, currency }) {
    const { aiEnabled } = usePage().props;
    const c = a.candidate || {};
    const [open, setOpen] = useState(false);
    const [status, setStatus] = useState(a.status);
    const [reason, setReason] = useState(a.rejection_reason || '');
    const [saving, setSaving] = useState(false);
    const [hireOpen, setHireOpen] = useState(false);

    const hire = a.hire;
    const isHired = a.status === 'hired' || (hire && hire.status !== 'declined');
    const isWithdrawn = a.status === 'withdrawn';
    const isGone = !a.candidate;
    const canMove = !isHired && !isWithdrawn && !isGone;

    function submit(newStatus, rejectionReason) {
        setSaving(true);
        router.put(
            `/company/applications/${a.id}/status`,
            { status: newStatus, rejection_reason: rejectionReason ?? null },
            {
                preserveScroll: true,
                onError: (errors) => { setStatus(a.status); toast(Object.values(errors)[0], 'error'); },
                onFinish: () => setSaving(false),
            }
        );
    }

    function onStatusChange(e) {
        const next = e.target.value;
        setStatus(next);
        if (next === 'rejected') {
            setOpen(true); // reveal reason box, wait for confirm
        } else {
            submit(next, null);
        }
    }

    return (
        <div className="app-row" data-reveal="fade" style={{ flexWrap: 'wrap' }}>
            <div className="app-rank-badge">{c.rank_position ? `#${c.rank_position}` : '—'}</div>
            <div className="app-avatar">{c.initials || '?'}</div>

            <div className="app-info">
                <div className="app-name">
                    {isGone ? <span style={{ color: 'var(--text3)' }}>Closed account</span> : <Link href={`/candidate/${c.id}`} className="link-underline">{c.name}</Link>}
                </div>
                <div className="app-meta">
                    {c.headline ? `${c.headline} · ` : ''}applied {a.applied_at}
                    {a.sla_overdue && (
                        <span style={{ marginLeft: 8, color: 'var(--rose, #ef4444)', fontWeight: 600 }} title="Past the response SLA — hurting your trust score">
                            ⏰ overdue
                        </span>
                    )}
                    {a.awaiting_response && !a.sla_overdue && (
                        <span style={{ marginLeft: 8, color: 'var(--amber, #f59e0b)', fontWeight: 600 }} title="Awaiting your first response">
                            ● awaiting response
                        </span>
                    )}
                </div>
                {a.shared_contact && (
                    <div style={{ display: 'flex', flexWrap: 'wrap', gap: 8, marginTop: 6 }} title="Contact details the candidate chose to share">
                        {a.shared_contact.email && <a href={`mailto:${a.shared_contact.email}`} className="app-contact-chip">✉ {a.shared_contact.email}</a>}
                        {a.shared_contact.phone && <span className="app-contact-chip">📞 {a.shared_contact.phone}</span>}
                        {a.shared_contact.location && <span className="app-contact-chip">📍 {a.shared_contact.location}</span>}
                        {a.shared_contact.github_url && <a href={a.shared_contact.github_url} target="_blank" rel="noopener noreferrer" className="app-contact-chip">GitHub ↗</a>}
                        {a.shared_contact.linkedin_url && <a href={a.shared_contact.linkedin_url} target="_blank" rel="noopener noreferrer" className="app-contact-chip">LinkedIn ↗</a>}
                    </div>
                )}
            </div>

            <div className="app-right" style={{ gap: 10 }}>
                <span className="app-score">{(c.rank_score || 0).toLocaleString()} pts</span>
                {aiEnabled && (
                    <span title="AI-integrity human score" style={{ fontSize: 12, color: 'var(--emerald)' }}>{Math.round(c.human_score || 0)}% human</span>
                )}

                {a.has_resume ? (
                    <a href={`/company/applications/${a.id}/resume`} className="btn-sm btn-outline-sm pop-on-active">Résumé ↓</a>
                ) : (
                    <span style={{ fontSize: 12, color: 'var(--text4)' }}>No résumé</span>
                )}

                {isWithdrawn ? (
                    <span style={{ fontSize: 13, fontWeight: 700, color: 'var(--text3)', whiteSpace: 'nowrap' }}>↩ Withdrawn by candidate</span>
                ) : isHired ? (
                    <span style={{ fontSize: 13, fontWeight: 700, color: (HIRE_BADGE[hire?.status] || HIRE_BADGE.pending).color, whiteSpace: 'nowrap' }}>
                        {(HIRE_BADGE[hire?.status] || HIRE_BADGE.pending).label}
                    </span>
                ) : canMove && (
                    <>
                        <select
                            id={`status-${a.id}`}
                            aria-label={`Status of ${c.name}`}
                            className="form-input"
                            value={status}
                            onChange={onStatusChange}
                            disabled={saving}
                            style={{ width: 'auto', padding: '6px 10px', fontSize: 13 }}
                        >
                            {statuses.map((s) => (
                                <option key={s} value={s}>{STATUS_LABELS[s] || s}</option>
                            ))}
                        </select>
                        {a.status !== 'rejected' && (
                            <button type="button" className="btn-sm btn-primary-sm pop-on-active" onClick={() => setHireOpen((o) => !o)} title="Record a verified hire">
                                🎉 Mark hired
                            </button>
                        )}
                    </>
                )}

                {a.cover_letter && (
                    <button type="button" className="btn-sm btn-ghost pop-on-active" onClick={() => setOpen((o) => !o)}>
                        {open ? 'Hide' : 'Cover letter'}
                    </button>
                )}
            </div>

            {hireOpen && canMove && (
                <HireForm applicationId={a.id} candidateName={c.name} jobCurrency={currency} onDone={() => setHireOpen(false)} />
            )}

            {open && !hireOpen && (
                <div style={{ flexBasis: '100%', marginTop: 12, paddingTop: 12, borderTop: '1px solid var(--border)' }}>
                    {a.cover_letter && (
                        <p style={{ color: 'var(--text2)', fontSize: 14, lineHeight: 1.7, whiteSpace: 'pre-wrap', marginBottom: canMove && status === 'rejected' ? 16 : 0 }}>
                            {a.cover_letter}
                        </p>
                    )}
                    {canMove && status === 'rejected' && (
                        <div style={{ display: 'flex', gap: 10, alignItems: 'flex-start', flexWrap: 'wrap' }}>
                            <div style={{ flex: 1, minWidth: 240 }}>
                                <textarea
                                    id={`reason-${a.id}`}
                                    aria-label="Rejection reason"
                                    className="form-input"
                                    placeholder="Rejection reason (shown to help the candidate improve) — required, min 10 characters"
                                    value={reason}
                                    onChange={(e) => setReason(e.target.value)}
                                    rows={2}
                                    style={{ width: '100%' }}
                                    aria-invalid={reason.trim().length > 0 && reason.trim().length < 10}
                                />
                                <span style={{ fontSize: 12, color: 'var(--text4)' }}>
                                    {reason.trim().length < 10
                                        ? `A reason is required (${reason.trim().length}/10 characters).`
                                        : 'Thanks — transparent rejections keep your trust score healthy.'}
                                </span>
                            </div>
                            <button
                                type="button"
                                className="btn-sm btn-danger pop-on-active"
                                disabled={saving || reason.trim().length < 10}
                                onClick={() => submit('rejected', reason.trim())}
                            >
                                Confirm rejection
                            </button>
                        </div>
                    )}
                </div>
            )}
        </div>
    );
}

function HireForm({ applicationId, candidateName, jobCurrency, onDone }) {
    const [salary, setSalary] = useState('');
    const [currency, setCurrency] = useState(jobCurrency || 'INR');
    const [period, setPeriod] = useState('yearly');
    const [startsOn, setStartsOn] = useState('');
    const [saving, setSaving] = useState(false);
    const [errors, setErrors] = useState({});

    function submit() {
        setSaving(true);
        router.post(
            `/company/applications/${applicationId}/hire`,
            {
                offered_salary: salary === '' ? null : Number(salary),
                salary_currency: currency,
                salary_period: period,
                starts_on: startsOn || null,
            },
            {
                preserveScroll: true,
                onSuccess: () => onDone?.(),
                onError: setErrors,
                onFinish: () => setSaving(false),
            }
        );
    }

    return (
        <div style={{ flexBasis: '100%', marginTop: 12, paddingTop: 12, borderTop: '1px solid var(--border)' }}>
            <div style={{ fontSize: 13, color: 'var(--text2)', marginBottom: 10 }}>
                Record a verified hire for <strong>{candidateName}</strong>. Add the offer figure (optional) — {candidateName?.split(' ')[0] || 'the candidate'} confirms
                it on their side, and only they decide whether it feeds anonymous salary transparency.
            </div>
            <div style={{ display: 'flex', gap: 10, flexWrap: 'wrap', alignItems: 'flex-end' }}>
                <label style={{ fontSize: 12, color: 'var(--text3)' }}>
                    Offered salary
                    <input type="number" min="1" className="form-input" value={salary} onChange={(e) => setSalary(e.target.value)}
                        placeholder="e.g. 1800000" style={{ display: 'block', width: 160, marginTop: 4 }} />
                </label>
                <label style={{ fontSize: 12, color: 'var(--text3)' }}>
                    Currency
                    <select className="form-input" value={currency} onChange={(e) => setCurrency(e.target.value)} style={{ display: 'block', width: 120, marginTop: 4 }}>
                        {CURRENCIES.map(([code, label]) => <option key={code} value={code}>{label}</option>)}
                    </select>
                </label>
                <label style={{ fontSize: 12, color: 'var(--text3)' }}>
                    Period
                    <select className="form-input" value={period} onChange={(e) => setPeriod(e.target.value)} style={{ display: 'block', width: 110, marginTop: 4 }}>
                        <option value="yearly">per year</option>
                        <option value="monthly">per month</option>
                    </select>
                </label>
                <label style={{ fontSize: 12, color: 'var(--text3)' }}>
                    Start date
                    <input type="date" className="form-input" value={startsOn} onChange={(e) => setStartsOn(e.target.value)}
                        style={{ display: 'block', width: 150, marginTop: 4 }} />
                </label>
                <button type="button" className="btn-sm btn-primary-sm pop-on-active" disabled={saving} onClick={submit}>
                    {saving ? 'Recording…' : 'Record hire'}
                </button>
                <button type="button" className="btn-sm btn-ghost" disabled={saving} onClick={() => onDone?.()}>Cancel</button>
            </div>
            {Object.values(errors).map((message) => <div key={message} className="form-error" role="alert" style={{ marginTop: 8 }}>{message}</div>)}
        </div>
    );
}
