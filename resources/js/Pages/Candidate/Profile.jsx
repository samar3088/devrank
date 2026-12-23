import { Head, Link, useForm, usePage } from '@inertiajs/react';
import MainLayout from '@/Layouts/MainLayout';
import CandidateDocuments from '@/Components/CandidateDocuments';
import LoadingButton from '@/Components/LoadingButton';

const SECTIONS = [
    { title: 'About you', fields: [
        { name: 'name', label: 'Full name', autoComplete: 'name' },
        { name: 'phone', label: 'Phone', type: 'tel', autoComplete: 'tel', hint: 'Shared only with employers you choose when you apply.' },
        { name: 'headline', label: 'Headline', placeholder: 'e.g. Laravel developer' },
        { name: 'location', label: 'Location', placeholder: 'e.g. Pune' },
        { name: 'show_location', label: 'Show my location publicly', checkbox: true, hint: 'Off: only you, administrators and companies whose interest you accepted see it. Anonymous mode always hides it.' },
        { name: 'bio', label: 'Bio', multiline: true },
    ] },
    { title: 'Links', fields: [
        { name: 'website', label: 'Website', type: 'url', placeholder: 'https://' },
        { name: 'github_url', label: 'GitHub', type: 'url', placeholder: 'https://github.com/' },
        { name: 'linkedin_url', label: 'LinkedIn', type: 'url', placeholder: 'https://linkedin.com/in/' },
    ] },
    { title: 'Experience and job preferences', fields: [
        { name: 'experience_level', label: 'Experience level', options: ['junior', 'mid', 'senior', 'lead', 'principal'] },
        { name: 'years_of_experience', label: 'Years of experience', type: 'number', min: 0, max: 60 },
        { name: 'preferred_job_type', label: 'Preferred job type', options: ['full-time', 'part-time', 'contract', 'freelance', 'internship'] },
        { name: 'preferred_location', label: 'Preferred location', placeholder: 'e.g. Remote' },
        { name: 'salary_expectation', label: 'Salary expectation', placeholder: 'e.g. 12 LPA' },
    ] },
];

export default function Profile({ profile, documents }) {
    const { auth, flash } = usePage().props;
    const form = useForm(Object.fromEntries(Object.entries(profile).map(([key, value]) => [key, value ?? ''])));

    function submit(e) {
        e.preventDefault();
        form.put('/candidate/profile', { preserveScroll: 'errors' });
    }

    return (
        <MainLayout>
            <Head title="Edit profile" />
            <div className="container" style={{ paddingTop: 36, paddingBottom: 80, maxWidth: 820 }}>
                <div className="profile-header">
                    <h1>Edit profile</h1>
                    <p>
                        Keep your details correct. <Link href={`/candidate/${auth.user.id}`} className="link-underline">See your public profile</Link>
                    </p>
                </div>

                {flash?.success && <div className="flash-success" role="status">✓ {flash.success}</div>}

                <form onSubmit={submit}>
                    {SECTIONS.map(section => (
                        <div key={section.title} className="profile-section" data-reveal>
                            <h2 className="profile-section-title">{section.title}</h2>
                            <div className="form-row">
                                {section.fields.map(field => <Field key={field.name} field={field} form={form} />)}
                            </div>
                        </div>
                    ))}

                    <LoadingButton type="submit" className="btn btn-primary pop-on-active" loading={form.processing}>
                        Save changes
                    </LoadingButton>
                </form>

                <div style={{ marginTop: 32 }}>
                    <CandidateDocuments {...documents} />
                </div>
            </div>
        </MainLayout>
    );
}

function Field({ field, form }) {
    const { name, label, hint, options, multiline, checkbox, ...input } = field;
    const error = form.errors[name];
    const props = {
        id: name,
        value: form.data[name],
        onChange: e => form.setData(name, e.target.value),
        'aria-invalid': !!error,
        'aria-describedby': error || hint ? `${name}-note` : undefined,
    };

    if (checkbox) {
        return (
            <div className="form-group">
                <label className="form-label" style={{ display: 'flex', alignItems: 'center', gap: 8, minHeight: 44, cursor: 'pointer' }}>
                    <input type="checkbox" checked={!!form.data[name]} onChange={e => form.setData(name, e.target.checked)} aria-describedby={`${name}-note`} />
                    {label}
                </label>
                <span id={`${name}-note`} style={{ fontSize: 12, color: 'var(--text3)' }}>{hint}</span>
            </div>
        );
    }

    return (
        <div className="form-group" style={multiline ? { gridColumn: '1 / -1' } : undefined}>
            <label className="form-label" htmlFor={name}>{label}</label>
            {options ? (
                <select className="form-input" {...props}>
                    <option value="">Not set</option>
                    {options.map(o => <option key={o} value={o}>{o.charAt(0).toUpperCase() + o.slice(1)}</option>)}
                </select>
            ) : multiline ? (
                <textarea className="form-textarea" rows={4} maxLength={1000} {...props} />
            ) : (
                <input type="text" className="form-input" {...input} {...props} />
            )}
            {(error || hint) && (
                <span id={`${name}-note`} className={error ? 'form-error' : undefined} style={error ? undefined : { fontSize: 12, color: 'var(--text3)' }}>
                    {error || hint}
                </span>
            )}
        </div>
    );
}
