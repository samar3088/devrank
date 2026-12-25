import { Head, useForm, Link, usePage } from '@inertiajs/react';
import { useState } from 'react';
import CompanyLayout from '@/Layouts/CompanyLayout';
import LoadingButton from '@/Components/LoadingButton';
import CountUp from '@/Components/CountUp';
import JobFields, { Field, JobFormErrors, SkillErrors } from '@/Components/JobFields';

export default function EditJob() {
    const { job, tags, expiryDays, needsNewPeriod } = usePage().props;
    const [tagSearch, setTagSearch] = useState('');

    const form = useForm({
        title:           job.title           ?? '',
        description:     job.description     ?? '',
        requirements:    job.requirements    ?? '',
        benefits:        job.benefits        ?? '',
        job_type:        job.job_type        ?? 'full-time',
        work_mode:       job.work_mode       ?? 'onsite',
        location:        job.location        ?? '',
        experience_level: job.experience_level ?? '',
        experience_range: job.experience_range ?? '',
        salary_min:      job.salary_min      ? String(job.salary_min) : '',
        salary_max:      job.salary_max      ? String(job.salary_max) : '',
        salary_currency: job.salary_currency ?? 'INR',
        salary_period:   job.salary_period   ?? 'yearly',
        status:          job.status          ?? 'active',
        // A skill that was taken off the list since can no longer be saved with the job.
        tags:            job.tags?.map(t => t.id).filter(id => tags.some(t => t.id === id)) ?? [],
    });

    function handleSubmit(e) {
        e.preventDefault();
        form.put(`/company/jobs/${job.id}`, {
            onError: () => window.scrollTo({ top: 0, behavior: 'smooth' }),
        });
    }

    function toggleTag(tagId) {
        const current = [...form.data.tags];
        const index = current.indexOf(tagId);
        if (index > -1) {
            current.splice(index, 1);
        } else if (current.length < 10) {
            current.push(tagId);
        }
        form.setData('tags', current);
    }

    const filteredTags = tags.filter(t =>
        t.name.toLowerCase().includes(tagSearch.toLowerCase())
    );

    const selectedTagNames = tags
        .filter(t => form.data.tags.includes(t.id))
        .map(t => t.name);

    return (
        <CompanyLayout>
            <Head title={`Edit: ${job.title}`} />

            <div className="job-form-wrapper">
                {/* Header */}
                <div className="job-form-header">
                    <div style={{ fontSize: 13, color: 'var(--text3)', marginBottom: 10 }}>
                        <Link href="/company/jobs" style={{ color: 'var(--text3)', textDecoration: 'none' }}>My Jobs</Link>
                        {' '} › Edit
                    </div>
                    <h1>Edit Job Post</h1>
                    <p>Update the details for <strong>{job.title}</strong>.</p>
                </div>

                <JobFormErrors errors={form.errors} />

                <div className="layout-sidebar-right" style={{ gap: 24 }}>

                    {/* ── Left: Main Form ─────────────────────────────── */}
                    <form onSubmit={handleSubmit} data-reveal-stagger="70">

                        <JobFields form={form} salaryRequired={form.data.status === 'active'} />

                        {/* Status */}
                        <div className="job-form-section" data-reveal>
                            <div className="job-form-section-title">Listing Status</div>
                            <div>
                                <Field label="Status" error={form.errors.status} hint="Pausing a job hides it from the public board without deleting it.">
                                    <select
                                        className="form-select"
                                        value={form.data.status}
                                        onChange={e => form.setData('status', e.target.value)}
                                    >
                                        {job.status === 'expired' && <option value="expired">Expired — no longer listed</option>}
                                        <option value="active">Active — visible to candidates</option>
                                        <option value="paused">Paused — hidden from listing</option>
                                        <option value="closed">Closed — no more applications</option>
                                    </select>
                                </Field>
                                {needsNewPeriod && (
                                    <div style={{ fontSize: 13, color: 'var(--champagne)', marginTop: 8 }}>
                                        The end date of this job has passed. Set it to Active to open it for another {expiryDays} days. That uses one of your job posts for this month.
                                    </div>
                                )}
                                {job.closed_for_silence_at && (
                                    <div style={{ fontSize: 13, color: 'var(--coral)', marginTop: 8 }}>
                                        Closed because applicants were left waiting.{' '}
                                        <Link href={`/company/jobs/${job.id}/applicants`} style={{ color: 'inherit', textDecoration: 'underline' }}>Answer them all</Link>, then set it to Active.
                                    </div>
                                )}
                            </div>
                        </div>

                        {/* Actions */}
                        <div style={{ display: 'flex', gap: 12, alignItems: 'center' }}>
                            <LoadingButton
                                type="submit"
                                className="btn btn-primary pop-on-active"
                                loading={form.processing}
                                style={{ padding: '12px 28px', fontSize: 15 }}
                            >
                                Save Changes
                            </LoadingButton>
                            <Link href="/company/jobs" className="btn btn-ghost">
                                Discard
                            </Link>
                        </div>
                    </form>

                    {/* ── Right: Tag Picker ───────────────────────────── */}
                    <div data-reveal="right" style={{ position: 'sticky', top: 'calc(var(--nav-h) + 24px)' }}>
                        <div className="job-form-section" style={{ marginBottom: 0 }}>
                            <div className="job-form-section-title">
                                Tags
                                <span style={{ float: 'right', fontWeight: 400, color: 'var(--text3)', fontSize: 11 }}>
                                    {form.data.tags.length} / 10
                                </span>
                            </div>

                            {/* Selected tag pills */}
                            {form.data.tags.length > 0 && (
                                <div style={{ display: 'flex', flexWrap: 'wrap', gap: 6, marginBottom: 12 }}>
                                    {selectedTagNames.map((name, i) => (
                                        <span
                                            key={i}
                                            style={{
                                                display: 'inline-flex',
                                                alignItems: 'center',
                                                gap: 4,
                                                padding: '3px 10px',
                                                background: 'color-mix(in srgb, var(--violet) 18%, transparent)',
                                                border: '1px solid var(--violet-bright)',
                                                borderRadius: 999,
                                                fontSize: 12,
                                                color: 'var(--violet-bright)',
                                                fontWeight: 600,
                                            }}
                                        >
                                            {name}
                                            <button
                                                type="button"
                                                onClick={() => toggleTag(tags.find(t => t.name === name)?.id)}
                                                style={{ background: 'none', border: 'none', cursor: 'pointer', color: 'var(--violet-bright)', padding: 0, lineHeight: 1 }}
                                            >
                                                ×
                                            </button>
                                        </span>
                                    ))}
                                </div>
                            )}

                            <SkillErrors errors={form.errors} />

                            {/* Search */}
                            <input
                                type="text"
                                className="form-input"
                                aria-label="Search tags"
                                placeholder="Search tags..."
                                value={tagSearch}
                                onChange={e => setTagSearch(e.target.value)}
                                style={{ marginBottom: 10, fontSize: 13 }}
                            />

                            {/* Tag list */}
                            <div style={{ maxHeight: 320, overflowY: 'auto', display: 'flex', flexDirection: 'column', gap: 4 }}>
                                {filteredTags.length === 0 ? (
                                    <div style={{ fontSize: 13, color: 'var(--text3)', padding: '8px 0' }}>No tags found.</div>
                                ) : (
                                    filteredTags.map(tag => {
                                        const selected = form.data.tags.includes(tag.id);
                                        const disabled = !selected && form.data.tags.length >= 10;
                                        return (
                                            <button
                                                key={tag.id}
                                                type="button"
                                                disabled={disabled}
                                                onClick={() => toggleTag(tag.id)}
                                                style={{
                                                    display: 'flex',
                                                    alignItems: 'center',
                                                    justifyContent: 'space-between',
                                                    padding: '7px 10px',
                                                    borderRadius: 'var(--r)',
                                                    border: selected
                                                        ? '1px solid var(--violet-bright)'
                                                        : '1px solid transparent',
                                                    background: selected
                                                        ? 'color-mix(in srgb, var(--violet) 12%, transparent)'
                                                        : 'transparent',
                                                    cursor: disabled ? 'not-allowed' : 'pointer',
                                                    opacity: disabled ? 0.4 : 1,
                                                    textAlign: 'left',
                                                    fontSize: 13,
                                                    color: selected ? 'var(--violet-bright)' : 'var(--text2)',
                                                    transition: 'all 0.15s',
                                                    width: '100%',
                                                }}
                                            >
                                                <span>{tag.name}</span>
                                                {selected && <span style={{ fontSize: 11 }}>✓</span>}
                                            </button>
                                        );
                                    })
                                )}
                            </div>
                        </div>

                        {/* Job info card */}
                        <div style={{
                            marginTop: 16,
                            background: 'var(--surface)',
                            border: '1px solid var(--border)',
                            borderRadius: 'var(--r-lg)',
                            padding: 20,
                            fontSize: 13,
                            color: 'var(--text3)',
                            lineHeight: 1.7,
                        }}>
                            <div style={{ fontWeight: 700, color: 'var(--text2)', marginBottom: 8 }}>ℹ️ Job Info</div>
                            <div>Posted: <strong style={{ color: 'var(--text2)' }}>{job.published_at ? new Date(job.published_at).toLocaleDateString('en-IN', { day: 'numeric', month: 'short', year: 'numeric' }) : '—'}</strong></div>
                            <div style={{ marginTop: 4 }}>Expires: <strong style={{ color: 'var(--champagne)' }}>{job.expires_at ? new Date(job.expires_at).toLocaleDateString('en-IN', { day: 'numeric', month: 'short', year: 'numeric' }) : '—'}</strong></div>
                            <div style={{ marginTop: 4 }}>Applications: <strong style={{ color: 'var(--cyan)' }}><CountUp end={job.applications_count ?? 0} /></strong></div>
                            <div style={{ marginTop: 4 }}>Views: <strong><CountUp end={job.views_count ?? 0} /></strong></div>
                        </div>
                    </div>
                </div>
            </div>
        </CompanyLayout>
    );
}
