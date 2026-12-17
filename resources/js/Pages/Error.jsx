import { Head, Link } from '@inertiajs/react';
import MainLayout from '@/Layouts/MainLayout';

// Shown for 403 / 404 / 429 / 500 / 503 instead of Laravel's plain white page
// (bootstrap/app.php → withExceptions). Uses the existing layout and classes:
// a wording/handling fix, not a redesign.
const MESSAGES = {
    403: ['Not allowed', "Your account doesn't have access to this page."],
    404: ['Page not found', "This page doesn't exist or has moved."],
    429: ['Too many attempts', 'Please wait a minute, then try again.'],
    500: ['Something went wrong', 'Please try again in a moment.'],
    503: ['Back soon', 'DevRank is being updated. Please try again shortly.'],
};

export default function Error({ status }) {
    const [title, message] = MESSAGES[status] || MESSAGES[500];

    return (
        <MainLayout>
            <Head title={title} />
            <div className="container" style={{ padding: '96px 0', textAlign: 'center', maxWidth: 560 }}>
                <p style={{ color: 'var(--text3)', fontSize: 14, marginBottom: 8 }}>Error {status}</p>
                <h1 style={{ fontSize: '2rem', margin: '0 0 12px' }}>{title}</h1>
                <p style={{ color: 'var(--text2)', marginBottom: 28 }}>{message}</p>
                <div style={{ display: 'flex', gap: 12, justifyContent: 'center' }}>
                    <button type="button" className="btn btn-ghost" onClick={() => window.history.back()}>
                        ← Go back
                    </button>
                    <Link href="/" className="btn btn-primary">Home</Link>
                </div>
            </div>
        </MainLayout>
    );
}
