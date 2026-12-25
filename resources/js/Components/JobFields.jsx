import { cloneElement, useId } from 'react';
import { CURRENCIES, EXPERIENCE_LEVELS } from '@/lib/jobOptions';

/** One form control with its name, hint and error tied to it. */
export function Field({ label, error, hint, children }) {
    const id = useId();
    const note = (error || hint) ? `${id}-note` : undefined;
    return (
        <div className="form-group">
            <label className="form-label" htmlFor={id}>{label}</label>
            {cloneElement(children, { id, 'aria-invalid': !!error, 'aria-describedby': note })}
            {error ? <span id={note} className="form-error">{error}</span> : hint && <span id={note} className="form-hint">{hint}</span>}
        </div>
    );
}

/** The message on top of a refused job form: the reason itself when it belongs to no field. */
export function JobFormErrors({ errors }) {
    if (Object.keys(errors).length === 0) return null;
    return <div className="flash-error" role="alert">{errors.limit ?? 'Please fix the errors below before saving.'}</div>;
}

/** The server names one skill as "tags.3"; the person only sees the list. */
export function SkillErrors({ errors }) {
    const reasons = new Set(Object.keys(errors).filter(key => key.startsWith('tags')).map(key => errors[key]));
    return [...reasons].map(reason => <span key={reason} className="form-error" style={{ display: 'block', margin: '8px 0' }}>{reason}</span>);
}

const options = list => list.map(([value, text]) => <option key={value} value={value}>{text}</option>);

/** Everything a job says, the same for posting and editing. */
export default function JobFields({ form, salaryRequired }) {
    const field = (name, label, control, hint) => (
        <Field label={label} error={form.errors[name]} hint={hint}>
            {cloneElement(control, { value: form.data[name], onChange: e => form.setData(name, e.target.value) })}
        </Field>
    );
    const amount = placeholder => <input type="number" required={salaryRequired} min="1" step="1" className="form-input" placeholder={placeholder} />;

    return (
        <>
            <div className="job-form-section" data-reveal>
                <div className="job-form-section-title">Basic Information</div>
                {field('title', 'Job Title', <input type="text" className="form-input" placeholder="e.g. Senior React Developer" />)}
                {field('description', 'Job Description',
                    <textarea className="form-textarea" rows={6} placeholder="Describe the role, responsibilities, and what a typical day looks like..." />,
                    'Minimum 50 characters')}
                {field('requirements', 'Requirements', <textarea className="form-textarea" rows={4} placeholder="List the skills, experience, and qualifications required..." />)}
                {field('benefits', 'Benefits & Perks', <textarea className="form-textarea" rows={4} placeholder="What do you offer? Health insurance, remote work, learning budget..." />)}
            </div>

            <div className="job-form-section" data-reveal>
                <div className="job-form-section-title">Job Details</div>
                <div className="form-row">
                    {field('job_type', 'Job Type', (
                        <select className="form-select">
                            {options([['full-time', 'Full-time'], ['part-time', 'Part-time'], ['contract', 'Contract'], ['freelance', 'Freelance'], ['internship', 'Internship']])}
                        </select>
                    ))}
                    {field('work_mode', 'Work Mode', (
                        <select className="form-select">{options([['onsite', 'Onsite'], ['remote', 'Remote'], ['hybrid', 'Hybrid']])}</select>
                    ))}
                </div>
                <div className="form-row">
                    {field('location', 'Location', <input type="text" className="form-input" placeholder="e.g. Bengaluru" />)}
                    {field('experience_level', 'Experience Level', <select className="form-select">{options([['', 'Select level'], ...EXPERIENCE_LEVELS])}</select>)}
                </div>
                {field('experience_range', 'Experience Range', <input type="text" className="form-input" placeholder="e.g. 3-6 years" />)}
            </div>

            <div className="job-form-section" data-reveal>
                <div className="job-form-section-title">Salary</div>
                <div className="form-row">
                    {field('salary_min', 'Minimum', amount('e.g. 1800000'))}
                    {field('salary_max', 'Maximum', amount('e.g. 2400000'))}
                </div>
                <div className="form-row">
                    {field('salary_currency', 'Currency', <select className="form-select">{options(CURRENCIES)}</select>)}
                    {field('salary_period', 'Period', (
                        <select className="form-select">{options([['yearly', 'Per Year'], ['monthly', 'Per Month'], ['hourly', 'Per Hour']])}</select>
                    ))}
                </div>
            </div>
        </>
    );
}
