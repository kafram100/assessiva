import PracticeHubLayout from '@/Layouts/PracticeHubLayout';
import { Head, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import Modal from '@/Components/Modal';
import SecondaryButton from '@/Components/SecondaryButton';
import PrimaryButton from '@/Components/PrimaryButton';
import { sanitizeHtml } from '@/Utils/sanitizeHtml';

export default function Take({ practiceSession, questions }) {
    const { data, setData, post, processing } = useForm({
        responses: {},
    });

    const [currentIndex, setCurrentIndex] = useState(0);
    const question = questions[currentIndex];

    const handleResponse = (val) => {
        setData('responses', { ...data.responses, [question.id]: val });
    };

    const [showSubmitModal, setShowSubmitModal] = useState(false);

    const submitPractice = () => {
        setShowSubmitModal(true);
    };

    const confirmSubmit = () => {
        setShowSubmitModal(false);
        post(route('student.practice.submit', practiceSession.id));
    };

    return (
        <PracticeHubLayout>
            <Head title={`Practice Session ${practiceSession.id}`} />
            
            <div 
                className="mx-auto max-w-4xl py-8 select-none"
                onCopy={(e) => e.preventDefault()}
                onCut={(e) => e.preventDefault()}
                onContextMenu={(e) => e.preventDefault()}
                onKeyDown={(e) => {
                    if (e.ctrlKey && ['c', 'v', 'p', 's', 'x'].includes(e.key.toLowerCase())) {
                        e.preventDefault();
                    }
                }}
            >
                <div className="mb-6 flex items-center justify-between">
                    <h1 className="text-2xl font-bold text-theme-strong">20-Question Practice</h1>
                    <div className="text-sm font-medium text-theme-dim">
                        Question {currentIndex + 1} of {questions.length}
                    </div>
                </div>

                {question && (
                    <div className="rounded-2xl border border-theme-line bg-theme-elevated p-6 shadow-sm">
                        <div className="mb-4 text-xs font-semibold uppercase tracking-wider text-indigo-600 dark:text-indigo-400">
                            {question.q_type.replace('_', ' ')}
                        </div>
                        <div
                            className="prose prose-sm prose-invert mb-8 max-w-none text-theme-strong"
                            dangerouslySetInnerHTML={{ __html: sanitizeHtml(question.question_text) }}
                        />

                        {question.q_type === 'mcq' && (
                            <div className="space-y-3">
                                {['a', 'b', 'c', 'd', 'e'].map((opt) => {
                                    const text = question[`option_${opt}`];
                                    if (!text) return null;
                                    const isSelected = data.responses[question.id] === opt.toUpperCase();
                                    
                                    return (
                                        <button
                                            key={opt}
                                            onClick={() => handleResponse(opt.toUpperCase())}
                                            className={`w-full rounded-xl border p-4 text-left transition ${
                                                isSelected
                                                    ? 'border-indigo-500 bg-indigo-500/10 text-indigo-700 dark:text-indigo-200'
                                                    : 'border-theme-line bg-theme-surface hover:border-theme-dim'
                                            }`}
                                        >
                                            <div className="flex gap-4">
                                                <div className="font-bold uppercase text-theme-dim">{opt}</div>
                                                <div className="text-theme-strong">{text}</div>
                                            </div>
                                        </button>
                                    );
                                })}
                            </div>
                        )}

                        {(question.q_type === 'theory' || question.q_type === 'short_answer') && (
                            <div>
                                <textarea
                                    className="h-32 w-full rounded-xl border border-theme-line bg-theme-surface p-4 text-theme-strong focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500"
                                    placeholder="Type your answer here..."
                                    value={data.responses[question.id] || ''}
                                    onChange={(e) => handleResponse(e.target.value)}
                                />
                            </div>
                        )}

                        {question.q_type === 'fill_in' && (
                            <div>
                                <input
                                    type="text"
                                    className="w-full rounded-xl border border-theme-line bg-theme-surface p-4 text-theme-strong focus:border-indigo-500 focus:ring-1 focus:ring-indigo-500"
                                    placeholder="Type your brief answer..."
                                    value={data.responses[question.id] || ''}
                                    onChange={(e) => handleResponse(e.target.value)}
                                />
                            </div>
                        )}
                    </div>
                )}

                <div className="mt-8 flex justify-between">
                    <button
                        onClick={() => setCurrentIndex((c) => Math.max(0, c - 1))}
                        disabled={currentIndex === 0}
                        className="rounded-xl border border-theme-line px-6 py-2 font-medium text-theme-muted hover:bg-white/[0.04] disabled:opacity-50"
                    >
                        Previous
                    </button>
                    
                    {currentIndex === questions.length - 1 ? (
                        <button
                            onClick={submitPractice}
                            disabled={processing}
                            className="rounded-xl bg-indigo-600 px-4 sm:px-8 py-2 font-semibold text-white hover:bg-indigo-700 shadow-md shadow-indigo-600/20 disabled:opacity-50"
                        >
                            {processing ? 'Submitting...' : 'Submit Practice'}
                        </button>
                    ) : (
                        <button
                            onClick={() => setCurrentIndex((c) => Math.min(questions.length - 1, c + 1))}
                            className="rounded-xl bg-theme-surface px-6 py-2 font-medium text-theme-strong hover:bg-theme-line"
                        >
                            Next
                        </button>
                    )}
                </div>
                
                {/* Progress Indicators */}
                <div className="mt-12 flex flex-wrap gap-2">
                    {questions.map((q, i) => {
                        const hasAnswered = !!data.responses[q.id];
                        const isCurrent = i === currentIndex;
                        return (
                            <button
                                key={q.id}
                                onClick={() => setCurrentIndex(i)}
                                className={`flex h-8 w-8 items-center justify-center rounded-lg text-xs font-semibold transition ${
                                    isCurrent
                                        ? 'border-2 border-indigo-500 bg-theme-elevated text-indigo-600 dark:text-indigo-400'
                                        : hasAnswered
                                        ? 'bg-indigo-500/15 text-indigo-700 dark:text-indigo-300'
                                        : 'bg-theme-surface text-theme-dim hover:bg-theme-line'
                                }`}
                            >
                                {i + 1}
                            </button>
                        );
                    })}
                </div>
            </div>

            <Modal show={showSubmitModal} onClose={() => setShowSubmitModal(false)}>
                <div className="p-6">
                    <h2 className="text-lg font-medium text-theme-strong">
                        Submit Practice Session?
                    </h2>
                    <p className="mt-1 text-sm text-theme-dim">
                        Are you sure you want to submit your responses? You won't be able to change them afterwards.
                    </p>
                    <div className="mt-6 flex justify-end gap-3">
                        <SecondaryButton onClick={() => setShowSubmitModal(false)}>
                            Cancel
                        </SecondaryButton>
                        <PrimaryButton onClick={confirmSubmit} disabled={processing}>
                            {processing ? 'Submitting...' : 'Yes, Submit'}
                        </PrimaryButton>
                    </div>
                </div>
            </Modal>
        </PracticeHubLayout>
    );
}
