import { router } from '@inertiajs/react';
import { useState } from 'react';

/** Bookmark toggle for candidates. The saved state comes from the server. */
export default function SaveJobButton({ jobId, saved, className }) {
    const [busy, setBusy] = useState(false);

    function toggle() {
        router.visit(`/jobs/${jobId}/save`, {
            method: saved ? 'delete' : 'post',
            preserveScroll: true,
            preserveState: true,
            onStart: () => setBusy(true),
            onFinish: () => setBusy(false),
        });
    }

    return (
        <button type="button" className={className} onClick={toggle} disabled={busy} aria-pressed={saved}>
            {saved ? '🔖 Saved' : '🔖 Save Job'}
        </button>
    );
}
