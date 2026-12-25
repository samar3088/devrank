import { Head, useForm, Link, usePage } from '@inertiajs/react';
import CompanyLayout from '@/Layouts/CompanyLayout';
import LoadingButton from '@/Components/LoadingButton';
import JobFields, { JobFormErrors, SkillErrors } from '@/Components/JobFields';

export default function CreateJob() {
    const { tags, monthlyPostsRemaining } = usePage().props;

    const form = useForm({
        title: '',
        description: '',
        requirements: '',
        benefits: '',
        job_type: 'full-time',
        work_mode: 'onsite',
        location: '',
        experience_level: '',
        experience_range: '',
        salary_min: '',
        salary_max: '',
        salary_currency: 'INR',
        salary_period: 'yearly',
        tags: [],
    });

    function handleSubmit(e) {
        e.preventDefault();
        form.post('/company/jobs', {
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

    if (monthlyPostsRemaining <= 0) {
        return (
            <CompanyLayout>
                <Head title="Post a Job" />
                <div className="job-form-wrapper">
                    <div className="limit-warning">
                        ⚠️ You've reached your monthly job posting limit. Your limit resets at the start of next month.
                    </div>
                    <Link href="/company/jobs" className="btn-cancel">← Back to My Jobs</Link>
                </div>
            </CompanyLayout>
        );
    }

    return (
        <CompanyLayout>
            <Head title="Post a Job" />
            <div className="job-form-wrapper">
                <div className="job-form-header">
                    <h1>Post a New Job</h1>
                    <p>Fill in the details below. Posts remaining this month: {monthlyPostsRemaining}</p>
                </div>

                <form onSubmit={handleSubmit} data-reveal-stagger="70">
                    <JobFormErrors errors={form.errors} />
                    <JobFields form={form} salaryRequired />

                    {/* Tags */}
                    <div className="job-form-section" data-reveal>
                        <div className="job-form-section-title">Technology Tags</div>
                        <div className="tag-selector">
                            {tags.map(tag => (
                                <button
                                    key={tag.id}
                                    type="button"
                                    className={`tag-option ${form.data.tags.includes(tag.id) ? 'selected' : ''}`}
                                    onClick={() => toggleTag(tag.id)}
                                >
                                    {tag.name}
                                </button>
                            ))}
                        </div>
                        <div className="tag-count">{form.data.tags.length} / 10 tags selected</div>
                        <SkillErrors errors={form.errors} />
                    </div>

                    {/* Actions */}
                    <div className="form-actions">
                        <Link href="/company/jobs" className="btn-cancel">Cancel</Link>
                        <LoadingButton
                            type="submit"
                            loading={form.processing}
                            className="btn-submit pop-on-active"
                        >
                            {form.processing ? 'Publishing...' : 'Publish Job'}
                        </LoadingButton>
                    </div>
                </form>
            </div>
        </CompanyLayout>
    );
}
