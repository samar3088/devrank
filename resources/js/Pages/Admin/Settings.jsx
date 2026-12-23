import { useForm, usePage } from '@inertiajs/react';
import AdminLayout from '@/Layouts/AdminLayout';
import LoadingButton from '@/Components/LoadingButton';
import { toast } from '@/lib/dialog';

const FIELDS = [
    { name: 'daily_rewarded_replies', label: 'Forum answers that earn points, per person per day', hint: 'Later answers are still posted, without points. 0 to 100.', min: 0, max: 100 },
    { name: 'daily_reviews', label: 'Interview reviews a person can post per day', hint: '1 to 20.', min: 1, max: 20 },
    { name: 'review_cooldown_days', label: 'Days before a person can review the same company again', hint: '0 to 730. 0 means no waiting time.', min: 0, max: 730 },
    { name: 'silent_job_days', label: 'Days an applicant can wait for an answer before the job closes', hint: '15 to 90. After 14 days the company gets a notice with the closing date. A date already given does not change.', min: 15, max: 90 },
];

export default function AdminSettings() {
    const { limits } = usePage().props;
    const form = useForm({ ...limits });

    function submit(e) {
        e.preventDefault();
        form.put('/admin/settings', { preserveScroll: true, onSuccess: () => toast('Limits saved', 'success') });
    }

    return (
        <AdminLayout title="Limits">
            <div className="admin-page-header" data-reveal>
                <div>
                    <h1>Limits</h1>
                    <p>Changes apply at once. Points already earned stay as they are.</p>
                </div>
            </div>

            <form
                onSubmit={submit}
                style={{ background: 'var(--surface)', border: '1px solid var(--border)', borderRadius: 'var(--r-lg)', padding: 24, maxWidth: 620 }}
                data-reveal
            >
                {FIELDS.map(({ name, label, hint, min, max }) => (
                    <div className="form-group" key={name}>
                        <label className="form-label" htmlFor={name}>{label}</label>
                        <input
                            id={name} type="number" required min={min} max={max} step="1" style={{ maxWidth: 160 }}
                            className={`form-input${form.errors[name] ? ' is-error' : ''}`}
                            aria-describedby={`${name}-hint`}
                            value={form.data[name]}
                            onChange={e => form.setData(name, e.target.value)}
                        />
                        <div id={`${name}-hint`} style={{ fontSize: 12, color: 'var(--text3)', marginTop: 6 }}>{hint}</div>
                        {form.errors[name] && <div className="form-error">{form.errors[name]}</div>}
                    </div>
                ))}
                <LoadingButton type="submit" loading={form.processing} className="btn btn-primary">Save limits</LoadingButton>
            </form>
        </AdminLayout>
    );
}
