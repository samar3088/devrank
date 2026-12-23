import { router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import LoadingButton from '@/Components/LoadingButton';
import { confirmDialog } from '@/lib/dialog';

const MAX = 3;

/** Saved résumés and cover letters on the profile page. */
export default function CandidateDocuments({ resumes, letters }) {
    const [editingId, setEditingId] = useState(null);
    const editing = letters.find(l => l.id === editingId); // gone once the letter is deleted

    return (
        <>
            <Section title={`Résumés (${resumes.length} of ${MAX})`}
                hint="Private. An employer only gets the one you choose when you apply.">
                {resumes.map(r => (
                    <Row key={r.id} item={r}>
                        <a href={`/candidate/documents/${r.id}`} className="btn btn-ghost btn-sm">Download</a>
                    </Row>
                ))}
                {resumes.length < MAX && <ResumeForm />}
            </Section>

            <Section title={`Cover letters (${letters.length} of ${MAX})`}
                hint="Start from one of these when you apply, then adjust it for the job.">
                {letters.map(l => (
                    <Row key={l.id} item={l}>
                        <button type="button" className="btn btn-ghost btn-sm" aria-label={`Edit ${l.name}`} onClick={() => setEditingId(l.id)}>Edit</button>
                    </Row>
                ))}
                {(editing || letters.length < MAX) && (
                    <LetterForm key={editing?.id ?? 'new'} letter={editing} onDone={() => setEditingId(null)} />
                )}
            </Section>
        </>
    );
}

function Section({ title, hint, children }) {
    return (
        <div className="profile-section" data-reveal>
            <h2 className="profile-section-title">{title}</h2>
            <p className="doc-hint">{hint}</p>
            {children}
        </div>
    );
}

function Row({ item, children }) {
    async function remove() {
        if (await confirmDialog(`Delete “${item.name}”? Applications you already sent keep their copy.`, { title: 'Delete document', confirmText: 'Delete', danger: true })) {
            router.delete(`/candidate/documents/${item.id}`, { preserveScroll: true });
        }
    }

    return (
        <div className="doc-row">
            <span className="doc-name">{item.name}</span>
            {children}
            <button type="button" className="btn btn-ghost btn-sm" aria-label={`Delete ${item.name}`} onClick={remove}>Delete</button>
        </div>
    );
}

function ResumeForm() {
    const form = useForm({ type: 'resume', name: '', file: null });

    function submit(e) {
        e.preventDefault();
        form.post('/candidate/documents', { preserveScroll: true, forceFormData: true, onSuccess: () => { form.reset(); e.target.reset(); } });
    }

    return (
        <form onSubmit={submit} className="doc-form">
            <NameField id="resume-name" form={form} placeholder="e.g. Laravel résumé" />
            <div className="form-group">
                <label className="form-label" htmlFor="resume-file">File</label>
                <input id="resume-file" type="file" accept=".pdf,.doc,.docx" className="form-input" required
                    aria-describedby="resume-file-note" onChange={e => form.setData('file', e.target.files[0] ?? null)} />
                <span id="resume-file-note" className={form.errors.file ? 'form-error' : 'doc-hint'}>{form.errors.file || 'PDF, DOC or DOCX, up to 5 MB.'}</span>
            </div>
            <LoadingButton type="submit" className="btn btn-primary btn-sm" loading={form.processing}>Add résumé</LoadingButton>
        </form>
    );
}

function LetterForm({ letter, onDone }) {
    const form = useForm({ type: 'cover_letter', name: letter?.name ?? '', body: letter?.body ?? '' });

    function submit(e) {
        e.preventDefault();
        const options = { preserveScroll: true, onSuccess: () => { form.reset(); onDone(); } };
        letter ? form.put(`/candidate/documents/${letter.id}`, options) : form.post('/candidate/documents', options);
    }

    return (
        <form onSubmit={submit} className="doc-form">
            <NameField id="letter-name" form={form} placeholder="e.g. Startup roles" />
            <div className="form-group">
                <label className="form-label" htmlFor="letter-body">Cover letter</label>
                <textarea id="letter-body" className="form-textarea" rows={6} maxLength={2000} required
                    value={form.data.body} onChange={e => form.setData('body', e.target.value)} />
                {form.errors.body && <span className="form-error">{form.errors.body}</span>}
            </div>
            <LoadingButton type="submit" className="btn btn-primary btn-sm" loading={form.processing}>{letter ? 'Save letter' : 'Add cover letter'}</LoadingButton>
            {letter && <button type="button" className="btn btn-ghost btn-sm" onClick={onDone}>Cancel</button>}
        </form>
    );
}

function NameField({ id, form, placeholder }) {
    return (
        <div className="form-group">
            <label className="form-label" htmlFor={id}>Name</label>
            <input id={id} type="text" className="form-input" maxLength={80} required placeholder={placeholder}
                value={form.data.name} onChange={e => form.setData('name', e.target.value)} />
            {form.errors.name && <span className="form-error">{form.errors.name}</span>}
        </div>
    );
}
