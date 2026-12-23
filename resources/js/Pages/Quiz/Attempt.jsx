import { Head, router, usePage } from '@inertiajs/react';
import { useState, useEffect, useRef } from 'react';
import Editor from '@monaco-editor/react';
import MainLayout from '@/Layouts/MainLayout';
import { csrfHeaders } from '@/lib/csrf';
import { toast } from '@/lib/dialog';

export default function QuizAttempt() {
    const { quiz, attemptId, attemptNumber, secondsLeft, savedAnswers } = usePage().props;
    const questions   = quiz.questions;

    const [currentIndex, setCurrentIndex]   = useState(0);
    const [answers, setAnswers]             = useState(savedAnswers);
    const [timeLeft, setTimeLeft]           = useState(secondsLeft);
    const [submitting, setSubmitting]       = useState(false);
    const [submitted, setSubmitted]         = useState(() => Object.fromEntries(Object.keys(savedAnswers).map(id => [id, true])));
    const [aiFlagWarning, setAiFlagWarning] = useState(false);
    const [runResults, setRunResults]       = useState({});
    const [running, setRunning]             = useState(false);

    const pasteCount        = useRef({});
    const questionStartTime = useRef({});
    const finished          = useRef(false);

    const currentQ = questions[currentIndex];

    // ── Timer ────────────────────────────────────────────────────
    useEffect(() => {
        if (timeLeft <= 0) { finishOnTimeout(); return; }
        const t = setTimeout(() => setTimeLeft(s => s - 1), 1000);
        return () => clearTimeout(t);
    }, [timeLeft]);

    // Track time per question
    useEffect(() => {
        questionStartTime.current[currentQ.id] = Date.now();
    }, [currentIndex]);

    // ── Handlers ─────────────────────────────────────────────────
    function setOptionAnswer(questionId, optionId) {
        setAnswers(prev => ({ ...prev, [questionId]: { selectedOptionId: optionId, answerText: null } }));
        setSubmitted(prev => ({ ...prev, [questionId]: false })); // a changed choice is saved again
    }

    function setCodeAnswer(questionId, code) {
        setAnswers(prev => ({ ...prev, [questionId]: { selectedOptionId: null, answerText: code ?? '' } }));
    }

    function handlePaste(questionId) {
        pasteCount.current[questionId] = (pasteCount.current[questionId] || 0) + 1;
        setAiFlagWarning(true);
        setTimeout(() => setAiFlagWarning(false), 4000);
    }

    // ── Run sample tests (Judge0) without submitting ─────────────
    async function runSampleTests() {
        const code = answers[currentQ.id]?.answerText ?? (currentQ.starter_code || '');
        if (!code.trim()) return;
        setRunning(true);
        try {
            const res = await fetch(`/quiz/attempt/${attemptId}/run`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', ...csrfHeaders() },
                body: JSON.stringify({ question_id: currentQ.id, answer_text: code }),
            });
            const data = await res.json();
            setRunResults(prev => ({ ...prev, [currentQ.id]: data }));
        } catch {
            setRunResults(prev => ({ ...prev, [currentQ.id]: { ran: false } }));
        } finally {
            setRunning(false);
        }
    }

    // ── Save one answer ───────────────────────────────────────────
    async function saveAnswer(question) {
        const answer = answers[question.id];
        if (!answer || submitted[question.id]) return true;

        const startedAt = questionStartTime.current[question.id] || Date.now();

        setSubmitting(true);
        try {
            const res = await fetch(`/quiz/attempt/${attemptId}/answer`, {
                method:  'POST',
                headers: { 'Content-Type': 'application/json', ...csrfHeaders() },
                body: JSON.stringify({
                    question_id:        question.id,
                    selected_option_id: answer.selectedOptionId,
                    answer_text:        answer.answerText,
                    paste_count:        pasteCount.current[question.id] || 0,
                    time_spent_seconds: Math.round((Date.now() - startedAt) / 1000),
                }),
            });
            const data = await res.json();
            if (!res.ok) throw new Error(data.message);
            setSubmitted(prev => ({ ...prev, [question.id]: true }));
            if (data.ai_flagged) setAiFlagWarning(true);
            return true;
        } catch (e) {
            toast(e.message || 'Your answer was not saved. Please try again.', 'error');
            return false;
        } finally {
            setSubmitting(false);
        }
    }

    // Every way of leaving a question saves its answer first.
    async function goTo(index) {
        if (await saveAnswer(currentQ)) setCurrentIndex(index);
    }

    async function handleSubmitAll() {
        if (submitting) return;
        if (await saveAnswer(currentQ)) finish();
    }

    // Time ran out: save what is on screen if the server still accepts it, then submit.
    async function finishOnTimeout() {
        await saveAnswer(currentQ);
        finish();
    }

    function finish() {
        if (finished.current) return;
        finished.current = true;
        setSubmitting(true);
        router.post(`/quiz/attempt/${attemptId}/complete`, {}, {
            onError:  () => { finished.current = false; },
            onFinish: () => setSubmitting(false),
        });
    }

    function formatTime(s) {
        const m = Math.floor(s / 60);
        return `${m}:${(s % 60).toString().padStart(2, '0')}`;
    }

    const answeredCount   = Object.keys(answers).length;
    const timerDanger     = timeLeft <= 120;
    const progressPercent = Math.round(((currentIndex + 1) / questions.length) * 100);

    return (
        <MainLayout>
            <Head title={`${quiz.title} — Quiz`} />
            <div className="quiz-attempt-wrapper">

                {/* ── Top bar ─────────────────────────────────── */}
                <div className="quiz-topbar">
                    <div className="quiz-topbar-left">
                        <span className="quiz-title-sm">{quiz.title}</span>
                        {attemptNumber > 1 && (
                            <span style={{ fontSize: 11, color: 'var(--champagne)', background: 'var(--champagne-soft)', border: '1px solid var(--champagne-border)', padding: '2px 8px', borderRadius: 999 }}>
                                Attempt {attemptNumber}
                            </span>
                        )}
                        <span style={{ color: 'var(--text3)', fontSize: 13 }}>
                            Q {currentIndex + 1} / {questions.length}
                        </span>
                    </div>
                    <div style={{ display: 'flex', alignItems: 'center', gap: 20 }}>
                        <span style={{ fontSize: 12, color: 'var(--text3)' }}>
                            {answeredCount}/{questions.length} answered
                        </span>
                        <div className={`quiz-timer${timerDanger ? ' danger' : ''}`}>
                            ⏱ {formatTime(timeLeft)}
                        </div>
                    </div>
                </div>

                {/* Progress bar */}
                <div style={{ height: 3, background: 'var(--surface2)' }}>
                    <div style={{ height: '100%', width: `${progressPercent}%`, background: 'var(--violet-bright)', transition: 'width 0.3s ease' }} />
                </div>

                {/* AI flag warning */}
                {aiFlagWarning && (
                    <div style={{ background: 'color-mix(in srgb, var(--coral) 12%, transparent)', border: '1px solid color-mix(in srgb, var(--coral) 30%, transparent)', color: 'var(--coral)', fontSize: 13, padding: '10px 20px', textAlign: 'center' }}>
                        ⚠️ Paste detected — this has been logged. Pasting code from external sources will be flagged.
                    </div>
                )}

                {/* ── Question area ────────────────────────────── */}
                <div className="quiz-content">
                    <div className="quiz-question-card" data-reveal="fade">

                        {/* Header */}
                        <div style={{ display: 'flex', alignItems: 'center', gap: 10, marginBottom: 16 }}>
                            <span style={{ fontSize: 12, fontWeight: 700, textTransform: 'uppercase', letterSpacing: '.08em', color: 'var(--text3)' }}>
                                Question {currentIndex + 1}
                            </span>
                            <span className={`quiz-type-badge ${currentQ.type}`}>
                                {currentQ.type === 'mcq' ? '📋 Multiple Choice' : '💻 Coding'}
                            </span>
                            <span style={{ marginLeft: 'auto', fontSize: 12, color: 'var(--champagne)', fontWeight: 600 }}>
                                {currentQ.marks} marks
                            </span>
                        </div>

                        {/* Question body */}
                        <div style={{ fontSize: 16, lineHeight: 1.8, color: 'var(--text)', marginBottom: 24, whiteSpace: 'pre-wrap' }}>
                            {currentQ.body}
                        </div>

                        {/* ── MCQ options ──────────────────────── */}
                        {currentQ.type === 'mcq' && (
                            <div style={{ display: 'flex', flexDirection: 'column', gap: 10 }}>
                                {currentQ.options.map((opt, i) => {
                                    const selected = answers[currentQ.id]?.selectedOptionId === opt.id;
                                    return (
                                        <button
                                            key={opt.id}
                                            onClick={() => setOptionAnswer(currentQ.id, opt.id)}
                                            style={{
                                                display: 'flex', alignItems: 'center', gap: 14,
                                                padding: '14px 18px', borderRadius: 'var(--r)',
                                                border: selected ? '2px solid var(--violet-bright)' : '1px solid var(--border)',
                                                background: selected ? 'color-mix(in srgb, var(--violet) 12%, transparent)' : 'var(--surface)',
                                                cursor: 'pointer', textAlign: 'left', transition: 'all 0.15s', width: '100%',
                                            }}
                                        >
                                            <span style={{ width: 28, height: 28, borderRadius: '50%', flexShrink: 0, display: 'flex', alignItems: 'center', justifyContent: 'center', fontSize: 12, fontWeight: 700, background: selected ? 'var(--violet-bright)' : 'var(--surface2)', color: selected ? '#fff' : 'var(--text3)' }}>
                                                {String.fromCharCode(65 + i)}
                                            </span>
                                            <span style={{ fontSize: 14, color: selected ? 'var(--text)' : 'var(--text2)', lineHeight: 1.5 }}>
                                                {opt.option_text}
                                            </span>
                                        </button>
                                    );
                                })}
                            </div>
                        )}

                        {/* ── Coding — Monaco Editor ───────────── */}
                        {currentQ.type === 'coding' && (
                            <div>
                                <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', marginBottom: 8 }}>
                                    <span style={{ fontSize: 12, color: 'var(--text3)', fontWeight: 600 }}>
                                        Language: <span style={{ color: 'var(--cyan)' }}>{currentQ.language || 'javascript'}</span>
                                    </span>
                                    <span style={{ fontSize: 11, color: 'var(--coral)' }}>⚠ Do not paste from external sources</span>
                                </div>

                                {/* Monaco Editor */}
                                <div style={{ border: '1px solid var(--border)', borderRadius: 'var(--r)', overflow: 'hidden' }}
                                    onPaste={() => handlePaste(currentQ.id)}
                                >
                                    <Editor
                                        height="320px"
                                        language={currentQ.language || 'javascript'}
                                        theme="vs-dark"
                                        value={answers[currentQ.id]?.answerText ?? (currentQ.starter_code || '')}
                                        onChange={val => setCodeAnswer(currentQ.id, val)}
                                        options={{
                                            fontSize:            14,
                                            fontFamily:          "'JetBrains Mono', 'Fira Code', monospace",
                                            minimap:             { enabled: false },
                                            scrollBeyondLastLine: false,
                                            wordWrap:            'on',
                                            lineNumbers:         'on',
                                            tabSize:             2,
                                            automaticLayout:     true,
                                            padding:             { top: 12, bottom: 12 },
                                        }}
                                    />
                                </div>

                                <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', marginTop: 6, flexWrap: 'wrap', gap: 8 }}>
                                    <span style={{ fontSize: 11, color: 'var(--text3)' }}>
                                        {(answers[currentQ.id]?.answerText || '').length} characters
                                        {currentQ.hidden_test_count > 0 && ` · graded against ${currentQ.hidden_test_count} hidden test${currentQ.hidden_test_count === 1 ? '' : 's'}`}
                                    </span>
                                    {currentQ.runnable && (
                                        <button type="button" className="btn-sm btn-outline-sm pop-on-active" disabled={running} onClick={runSampleTests}>
                                            {running ? 'Running…' : '▶ Run sample tests'}
                                        </button>
                                    )}
                                </div>

                                {/* Sample test cases */}
                                {currentQ.sample_tests?.length > 0 && (
                                    <div style={{ marginTop: 12 }}>
                                        <div style={{ fontSize: 12, fontWeight: 600, color: 'var(--text3)', marginBottom: 6 }}>Sample tests</div>
                                        {currentQ.sample_tests.map((t, i) => {
                                            const r = runResults[currentQ.id]?.results?.filter(x => x.is_sample)?.[i];
                                            return (
                                                <div key={i} style={{ fontSize: 12, fontFamily: 'var(--font-mono, monospace)', background: 'var(--surface, #0f172a)', border: '1px solid var(--border)', borderRadius: 8, padding: '8px 10px', marginBottom: 6 }}>
                                                    <div><span style={{ color: 'var(--text4)' }}>input:</span> {t.input || '—'}</div>
                                                    <div><span style={{ color: 'var(--text4)' }}>expected:</span> {t.expected}</div>
                                                    {r && (
                                                        <div style={{ marginTop: 4, color: r.passed ? 'var(--emerald, #10b981)' : 'var(--rose, #ef4444)' }}>
                                                            {r.passed ? '✓ passed' : `✗ ${r.status}`}{r.actual != null && !r.passed ? ` · got: ${r.actual}` : ''}
                                                        </div>
                                                    )}
                                                </div>
                                            );
                                        })}
                                        {runResults[currentQ.id] && runResults[currentQ.id].ran === false && (
                                            <div style={{ fontSize: 12, color: 'var(--amber, #f59e0b)' }}>Couldn’t run right now — your submission will still be graded.</div>
                                        )}
                                    </div>
                                )}
                            </div>
                        )}
                    </div>

                    {/* ── Navigation ───────────────────────────── */}
                    <div className="quiz-nav">
                        <button className="btn btn-ghost" onClick={() => goTo(currentIndex - 1)} disabled={currentIndex === 0 || submitting}>
                            ← Previous
                        </button>

                        {/* Question dots */}
                        <div style={{ display: 'flex', gap: 6, flexWrap: 'wrap', justifyContent: 'center' }}>
                            {questions.map((q, i) => (
                                <button
                                    key={q.id}
                                    disabled={submitting}
                                    onClick={() => goTo(i)}
                                    style={{
                                        width: 32, height: 32, borderRadius: 6, fontSize: 12, fontWeight: 700, cursor: 'pointer',
                                        border: i === currentIndex ? '2px solid var(--violet-bright)' : '1px solid var(--border)',
                                        background: answers[q.id]
                                            ? 'color-mix(in srgb, var(--emerald) 20%, transparent)'
                                            : i === currentIndex
                                                ? 'color-mix(in srgb, var(--violet) 15%, transparent)'
                                                : 'var(--surface)',
                                        color: answers[q.id]
                                            ? 'var(--emerald)'
                                            : i === currentIndex ? 'var(--violet-bright)' : 'var(--text3)',
                                    }}
                                >
                                    {i + 1}
                                </button>
                            ))}
                        </div>

                        {currentIndex < questions.length - 1 ? (
                            <button className="btn btn-primary pop-on-active" onClick={() => goTo(currentIndex + 1)} disabled={submitting}>
                                {submitting ? 'Saving…' : 'Next →'}
                            </button>
                        ) : (
                            <button
                                className="btn btn-primary pop-on-active"
                                style={{ background: 'var(--emerald)', borderColor: 'var(--emerald)' }}
                                onClick={handleSubmitAll}
                                disabled={submitting}
                            >
                                {submitting ? 'Submitting…' : '✓ Submit Quiz'}
                            </button>
                        )}
                    </div>
                </div>
            </div>
        </MainLayout>
    );
}
