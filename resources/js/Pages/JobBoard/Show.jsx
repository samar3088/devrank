import { Head, Link, usePage, useForm } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { toast, confirmDialog, copyToClipboard } from '@/lib/dialog';
import { formatSalary } from '@/lib/salary';
import { replyTime } from '@/lib/replyTime';
import MainLayout from '@/Layouts/MainLayout';
import LoadingButton from '@/Components/LoadingButton';
import SaveJobButton from '@/Components/SaveJobButton';
import CountUp from '@/Components/CountUp';
import { FullFooter } from '@/Components/Footer';

export default function JobShow() {
    const { job, isOpen, auth, hasApplied, canApply, applyLimit, isSaved, flash, shareable, documents, reply_days } = usePage().props;

    function getInitials(name) {
        if (!name) return '?';
        return name.split(' ').map(n => n[0]).join('').toUpperCase().slice(0, 2);
    }

    function daysLeft(date) {
        if (!date) return '';
        const diff = Math.ceil((new Date(date) - new Date()) / (1000 * 60 * 60 * 24));
        if (diff <= 0) return 'Expired';
        return `${diff} days left`;
    }

    function renderLines(text) {
        if (!text) return null;
        return text.split('\n').filter(l => l.trim()).map((line, i) => {
            const trimmed = line.replace(/^[-•]\s*/, '').trim();
            if (!trimmed) return null;
            return <div key={i} className="req-item">{trimmed}</div>;
        });
    }

    const salary = formatSalary(job);
    const companyName = job.company?.company_name ?? 'Closed account';
    const trustScore = job.company?.trust_score || 0;
    const stars = '★'.repeat(Math.round(trustScore / 20));

    return (
        <MainLayout>
            <Head title={job.title} />
            <div className="job-detail-container">
                {/* Breadcrumb */}
                <div className="job-detail-breadcrumb">
                    <Link href="/jobs">Jobs</Link> › <span>{companyName}</span> › {job.title}
                </div>

                {/* Flash */}
                {flash?.success && (
                    <div style={{ background: 'var(--emerald-soft)', border: '1px solid var(--emerald-border)', color: 'var(--emerald)', padding: '12px 18px', borderRadius: 'var(--r)', marginBottom: '16px', fontSize: '14px' }}>
                        ✓ {flash.success}
                    </div>
                )}
                {flash?.error && (
                    <div style={{ background: 'var(--coral-soft)', border: '1px solid var(--coral-border)', color: 'var(--coral)', padding: '12px 18px', borderRadius: 'var(--r)', marginBottom: '16px', fontSize: '14px' }}>
                        {flash.error}
                    </div>
                )}

                {!isOpen && (
                    <div style={{ background: 'var(--surface)', border: '1px solid var(--border)', color: 'var(--text2)', padding: '12px 18px', borderRadius: 'var(--r)', marginBottom: '16px', fontSize: '14px' }}>
                        This job is no longer open. You can see it because you applied.
                    </div>
                )}

                <div className="job-detail-layout">
                    {/* Main Content */}
                    <div>
                        {/* Job Hero */}
                        <div className="job-hero" data-reveal>
                            <div className="job-hero-top">
                                <div>
                                    <div className="job-hero-company">
                                        <div className="job-hero-logo">{getInitials(companyName)}</div>
                                        <div>
                                            <span className="job-hero-company-name">{companyName}</span>
                                            <div className="job-hero-badges">
                                                {trustScore >= 80 && <span className="badge badge-amber">🏅 Transparent</span>}
                                                {trustScore >= 70 && <span className="badge badge-cyan">✅ Trusted Hirer</span>}
                                                <span className="stars-sm">{stars}</span>
                                                <span style={{ fontSize: '11px', color: 'var(--text3)' }}>{trustScore}/100 Trust</span>
                                            </div>
                                        </div>
                                    </div>
                                    <h2>{job.title}</h2>
                                    <div className="job-hero-meta">
                                        <span>📍 {job.location || job.work_mode}</span>
                                        <span>⏱ {job.job_type}</span>
                                        {job.experience_range && <span>🧑‍💼 {job.experience_range}</span>}
                                        <span>⏳ Posted {new Date(job.published_at || job.created_at).toLocaleDateString('en-IN', { day: 'numeric', month: 'short' })}</span>
                                        <span>👥 <CountUp end={job.applications_count} /> applicants</span>
                                    </div>
                                </div>
                                {salary && <div className="job-hero-salary" style={{ textAlign: 'right' }}>{salary}</div>}
                            </div>
                            {job.tags?.length > 0 && (
                                <div className="tags" style={{ marginTop: '16px' }}>
                                    {job.tags.map(tag => <span key={tag.id} className="tag tag-static">{tag.name}</span>)}
                                </div>
                            )}
                        </div>

                        {job.description && (
                            <div className="section-block"><h4>About the Role</h4><p style={{ whiteSpace: 'pre-line' }}>{job.description}</p></div>
                        )}
                        {job.requirements && (
                            <div className="section-block"><h4>Requirements</h4>{renderLines(job.requirements)}</div>
                        )}
                        {job.benefits && (
                            <div className="section-block"><h4>What We Offer</h4>{renderLines(job.benefits)}</div>
                        )}
                    </div>

                    {/* Apply Sidebar */}
                    <div className="apply-box" data-reveal="right">
                        {salary && <div className="apply-salary" style={{ marginBottom: 16 }}>{salary}</div>}

                        {hasApplied ? (
                            <div style={{ background: 'var(--emerald-soft)', border: '1px solid var(--emerald-border)', color: 'var(--emerald)', padding: '12px', borderRadius: 'var(--r)', textAlign: 'center', fontWeight: 600, marginBottom: '10px' }}>
                                ✅ You've already applied
                                <Link href="/my-applications" style={{ display: 'block', marginTop: 4, fontSize: 13, color: 'inherit', textDecoration: 'underline' }}>See where it stands</Link>
                            </div>
                        ) : auth?.user?.roles?.includes('candidate') ? (
                            <ApplyForm jobId={job.id} canApply={canApply} applyLimit={applyLimit} shareable={shareable} documents={documents} />
                        ) : auth?.user ? (
                            <div style={{ textAlign: 'center', padding: '12px', color: 'var(--text3)', fontSize: '13px' }}>
                                Only candidates can apply to jobs.
                            </div>
                        ) : (
                            <Link href="/account" className="apply-btn-full">Log In to Apply</Link>
                        )}

                        {isOpen && auth?.user?.roles?.includes('candidate') && (
                            <SaveJobButton jobId={job.id} saved={isSaved} className="save-btn-full" />
                        )}
                        <hr className="apply-divider" />

                        <div style={{ display: 'flex', flexDirection: 'column', gap: '10px' }}>
                            <div className="apply-stat-row"><span className="apply-stat-label">Deadline</span><span className="apply-stat-value">{isOpen ? daysLeft(job.expires_at) : 'Closed'}</span></div>
                            <div className="apply-stat-row"><span className="apply-stat-label">Applicants</span><span className="apply-stat-value"><CountUp end={job.applications_count} /></span></div>
                            <div className="apply-stat-row"><span className="apply-stat-label">Reply time</span><span className="apply-stat-value">{replyTime(reply_days)}</span></div>
                            <div className="apply-stat-row"><span className="apply-stat-label">Work Mode</span><span className="apply-stat-value">{job.work_mode}</span></div>
                            <div className="apply-stat-row"><span className="apply-stat-label">Experience</span><span className="apply-stat-value">{job.experience_range || job.experience_level || '—'}</span></div>
                        </div>

                        {!hasApplied && canApply && (
                            <div className="apply-match">🎯 Candidates with relevant skills are a strong match!</div>
                        )}

                        <hr className="apply-divider" />
                        <div className="apply-share-title">Share This Job</div>
                        <div className="apply-share-btns">
                            <button className="apply-share-btn" title="Copy link" onClick={() => {
                                copyToClipboard(window.location.href).then(
                                    () => toast('Link copied', 'success'),
                                    () => toast('Could not copy link', 'error'),
                                );
                            }}>🔗</button>
                            <button className="apply-share-btn" title="Share on X" onClick={() => window.open(`https://twitter.com/intent/tweet?url=${encodeURIComponent(window.location.href)}&text=${encodeURIComponent(job.title)}`, '_blank')}>𝕏</button>
                            <button className="apply-share-btn" title="Share on LinkedIn" onClick={() => window.open(`https://www.linkedin.com/shareArticle?url=${encodeURIComponent(window.location.href)}&title=${encodeURIComponent(job.title)}`, '_blank')}>in</button>
                            <button className="apply-share-btn" title="Share by email" onClick={() => window.open(`mailto:?subject=${encodeURIComponent(job.title)}&body=${encodeURIComponent(window.location.href)}`)}>📧</button>
                        </div>
                    </div>
                </div>
                <FullFooter />
            </div>
        </MainLayout>
    );
}

const SHARE_FIELDS = [
    { key: 'email', label: 'Email' },
    { key: 'phone', label: 'Phone' },
    { key: 'location', label: 'Location' },
    { key: 'github', label: 'GitHub' },
    { key: 'linkedin', label: 'LinkedIn' },
];

function ApplyForm({ jobId, canApply, applyLimit, shareable, documents }) {
    // Only offer the contact fields the candidate actually has on their profile.
    const shareOptions = SHARE_FIELDS.filter(f => shareable?.[f.key]);
    const [resumeName, setResumeName] = useState('');
    const fileInput = useRef(null);

    const form = useForm({
        cover_letter: '',
        resume: null,
        resume_id: '',
        // Consent is given, never assumed: every box starts empty.
        shared_fields: [],
    });

    function handleSubmit(e) {
        e.preventDefault();
        form.post(`/jobs/${jobId}/apply`, {
            preserveScroll: true,
            forceFormData: true, // needed for the résumé file upload
            onSuccess: () => { form.reset(); clearFile(); },
        });
    }

    function clearFile() {
        form.setData('resume', null);
        setResumeName('');
        // Otherwise picking the same file again changes nothing and it is left out.
        if (fileInput.current) fileInput.current.value = '';
    }

    async function useLetter(e) {
        const letter = documents.letters.find(l => l.id === Number(e.target.value));
        if (!letter) return;
        const current = form.data.cover_letter.trim();
        const typed = current && !documents.letters.some(l => l.body.trim() === current);
        if (typed && !(await confirmDialog('Replace what you have written with this letter?', { title: 'Use saved letter', confirmText: 'Replace' }))) return;
        form.setData('cover_letter', letter.body);
    }

    function toggleShare(key) {
        const cur = form.data.shared_fields;
        form.setData('shared_fields', cur.includes(key) ? cur.filter(k => k !== key) : [...cur, key]);
    }

    if (!canApply) {
        return (
            <div style={{ background: 'var(--champagne-soft)', border: '1px solid var(--champagne-border)', color: 'var(--champagne)', padding: '12px', borderRadius: 'var(--r)', textAlign: 'center', fontSize: '13px', marginBottom: '10px' }}>
                {`⚠️ You have used all ${applyLimit} applications for this month.`}
            </div>
        );
    }

    return (
        <form onSubmit={handleSubmit} style={{ marginBottom: '10px' }}>
            {documents?.letters.length > 0 && (
                <select className="form-input" aria-label="Start from a saved cover letter" value="" onChange={useLetter} style={{ marginBottom: 8 }}>
                    <option value="">Start from a saved cover letter…</option>
                    {documents.letters.map(l => <option key={l.id} value={l.id}>{l.name}</option>)}
                </select>
            )}
            <textarea
                maxLength={2000}
                aria-label="Cover letter"
                style={{
                    width: '100%', minHeight: '80px', resize: 'vertical',
                    background: 'var(--bg2)', border: '1px solid var(--border2)',
                    color: 'var(--text)', borderRadius: 'var(--r)',
                    padding: '10px 12px', fontSize: '13px', lineHeight: '1.6',
                    outline: 'none', fontFamily: "'Geist', system-ui, sans-serif",
                    boxSizing: 'border-box', marginBottom: '10px',
                }}
                placeholder="Write a short cover letter (optional)..."
                value={form.data.cover_letter}
                onChange={e => form.setData('cover_letter', e.target.value)}
            />
            {form.errors.cover_letter && (
                <div style={{ color: 'var(--coral)', fontSize: '12px', marginBottom: '8px' }}>{form.errors.cover_letter}</div>
            )}

            {/* Résumé upload */}
            <div className="apply-field-group">
                <div className="apply-field-label">Résumé</div>
                {documents?.resumes.length > 0 ? (
                    <select className="form-input" aria-label="Choose a saved résumé" value={form.data.resume ? '' : form.data.resume_id} disabled={!!form.data.resume}
                        onChange={e => form.setData('resume_id', e.target.value)} style={{ marginBottom: 8 }}>
                        <option value="">{form.data.resume ? 'Using the uploaded file' : 'No résumé'}</option>
                        {documents.resumes.map(r => <option key={r.id} value={r.id}>{r.name}</option>)}
                    </select>
                ) : (
                    <div className="apply-field-hint" style={{ marginBottom: 8 }}>
                        <Link href="/candidate/profile" className="link-underline">Save up to 3 résumés</Link> in your profile to pick one here.
                    </div>
                )}
                <label className="apply-upload">
                    <input
                        ref={fileInput}
                        type="file"
                        accept=".pdf,.doc,.docx"
                        style={{ display: 'none' }}
                        onChange={e => { const f = e.target.files?.[0] || null; form.setData('resume', f); setResumeName(f?.name || ''); }}
                    />
                    <span className="apply-upload-btn">📎 {resumeName ? 'Change file' : 'Upload résumé'}</span>
                    <span className="apply-upload-name">{resumeName || 'PDF, DOC, DOCX · max 5 MB'}</span>
                </label>
                {form.data.resume && (
                    <button type="button" className="btn btn-ghost btn-sm" onClick={clearFile} style={{ marginTop: 6 }}>Remove file</button>
                )}
                {(form.errors.resume || form.errors.resume_id) && (
                    <div style={{ color: 'var(--coral)', fontSize: '12px', marginTop: '6px' }}>{form.errors.resume || form.errors.resume_id}</div>
                )}
            </div>

            {/* Information sharing consent */}
            {shareOptions.length > 0 && (
                <div className="apply-field-group">
                    <label className="apply-field-label">Share with this employer</label>
                    <div className="apply-share-opts">
                        {shareOptions.map(o => (
                            <label key={o.key} className="apply-share-opt">
                                <input
                                    type="checkbox"
                                    checked={form.data.shared_fields.includes(o.key)}
                                    onChange={() => toggleShare(o.key)}
                                />
                                <span>{o.label}</span>
                            </label>
                        ))}
                    </div>
                    <div className="apply-field-hint">Only the details you tick are revealed to this company.</div>
                </div>
            )}

            <LoadingButton type="submit" loading={form.processing} className="apply-btn-full pop-on-active">
                {form.processing ? 'Submitting...' : 'Apply Now'}
            </LoadingButton>
        </form>
    );
}
