import { useState } from 'react';

export default function QuestionReviewTable({
    questions,
    availableTopics = [],
    onChangeQuestions,
    onAddTopic,
    onConfirm,
    onCancel,
    submitting = false,
    confirmLabel = 'Confirm & Save Questions',
}) {
    const [newTopic, setNewTopic] = useState('');

    const activeCount = questions.filter((q) => !q.skip).length;
    const missingTopicCount = questions.filter(
        (q) => !q.skip && (!q.topic || !q.topic.trim()),
    ).length;

    const updateRow = (idx, patch) => {
        const next = questions.map((q, i) => (i === idx ? { ...q, ...patch } : q));
        onChangeQuestions(next);
    };

    const handleAddNewTopic = () => {
        const val = newTopic.trim();
        if (!val) return;
        onAddTopic?.(val);
        setNewTopic('');
    };

    return (
        <div className="space-y-4 rounded-xl border border-theme-line bg-theme-glass p-5 shadow">
            <div className="flex flex-wrap items-center justify-between gap-3 border-b border-theme-line pb-3">
                <div>
                    <h3 className="text-base font-semibold text-theme-strong">
                        Review Questions &amp; Topics ({activeCount} selected)
                    </h3>
                    <p className="text-xs text-theme-dim">
                        Verify each question&apos;s topic before saving. Questions without a topic cannot be saved.
                    </p>
                </div>

                <div className="flex items-center gap-2">
                    <input
                        type="text"
                        value={newTopic}
                        onChange={(e) => setNewTopic(e.target.value)}
                        onKeyDown={(e) => {
                            if (e.key === 'Enter') {
                                e.preventDefault();
                                handleAddNewTopic();
                            }
                        }}
                        placeholder="Add missing topic..."
                        className="rounded-md border border-theme-line bg-white/[0.04] px-2.5 py-1 text-xs text-theme-strong"
                    />
                    <button
                        type="button"
                        onClick={handleAddNewTopic}
                        className="btn-ai-secondary !py-1 !px-2.5 !text-xs"
                    >
                        + Topic
                    </button>
                </div>
            </div>

            {missingTopicCount > 0 && (
                <div className="rounded-lg border border-amber-500/40 bg-amber-500/10 p-3 text-xs text-amber-300">
                    {missingTopicCount} question(s) still need a topic assigned (or mark &quot;Skip&quot;) before saving.
                </div>
            )}

            <div className="max-h-[540px] overflow-y-auto space-y-3 pr-1">
                {questions.map((q, idx) => {
                    const needsAttention = !q.skip && (q.low_confidence || !q.topic);
                    return (
                        <div
                            key={idx}
                            className={`rounded-lg border p-3.5 text-sm transition ${
                                q.skip
                                    ? 'border-theme-line/40 bg-white/[0.01] opacity-50'
                                    : needsAttention
                                      ? 'border-amber-500/50 bg-amber-500/5'
                                      : 'border-theme-line bg-white/[0.03]'
                            }`}
                        >
                            <div className="flex flex-wrap items-start justify-between gap-3">
                                <div className="flex-1 min-w-[240px] space-y-1.5">
                                    <div className="flex flex-wrap items-center gap-2 text-xs">
                                        <span className="font-semibold text-theme-dim">#{idx + 1}</span>
                                        <span className="rounded bg-white/[0.08] px-2 py-0.5 uppercase text-[10px] font-semibold text-theme-strong">
                                            {(q.question_type || 'mcq').replace('_', ' ')}
                                        </span>
                                        {needsAttention && (
                                            <span className="rounded bg-amber-500/20 px-2 py-0.5 text-[10px] font-semibold text-amber-300">
                                                {!q.topic ? 'Missing topic' : 'Low confidence — please verify'}
                                            </span>
                                        )}
                                    </div>
                                    <p className="text-theme-strong leading-snug">{q.question_text}</p>
                                    {q.question_type === 'mcq' && q.options?.length > 0 && (
                                        <div className="text-xs text-theme-dim flex flex-wrap gap-x-4 gap-y-1 pt-1">
                                            {q.options.map((o) => (
                                                <span
                                                    key={o.key}
                                                    className={o.key === q.correct_answer ? 'text-emerald-400 font-semibold' : ''}
                                                >
                                                    {o.key}. {o.text}
                                                </span>
                                            ))}
                                        </div>
                                    )}
                                    {q.question_type !== 'mcq' && (q.model_answer || q.correct_answer) && (
                                        <p className="text-xs text-emerald-400/90 pt-1">
                                            Answer: {q.model_answer || q.correct_answer}
                                        </p>
                                    )}
                                </div>

                                <div className="w-full sm:w-64 shrink-0 space-y-2">
                                    <div>
                                        <label className="block text-[11px] font-medium text-theme-dim mb-1">
                                            Topic *
                                        </label>
                                        <select
                                            value={q.topic || ''}
                                            disabled={q.skip}
                                            onChange={(e) =>
                                                updateRow(idx, {
                                                    topic: e.target.value,
                                                    low_confidence: false,
                                                })
                                            }
                                            className="w-full rounded-md border border-theme-line bg-ai-navy-900/80 px-2.5 py-1.5 text-xs text-theme-strong"
                                        >
                                            <option value="">-- Select topic --</option>
                                            {availableTopics.map((t) => (
                                                <option key={t} value={t}>
                                                    {t}
                                                </option>
                                            ))}
                                        </select>
                                    </div>
                                    <label className="inline-flex items-center gap-1.5 text-xs text-theme-dim cursor-pointer">
                                        <input
                                            type="checkbox"
                                            checked={!!q.skip}
                                            onChange={(e) => updateRow(idx, { skip: e.target.checked })}
                                        />
                                        Skip this question
                                    </label>
                                </div>
                            </div>
                        </div>
                    );
                })}
            </div>

            <div className="flex flex-wrap items-center justify-end gap-3 border-t border-theme-line pt-3">
                <button
                    type="button"
                    onClick={onCancel}
                    disabled={submitting}
                    className="btn-ai-secondary"
                >
                    Back / Edit Upload
                </button>
                <button
                    type="button"
                    onClick={onConfirm}
                    disabled={submitting || activeCount === 0 || missingTopicCount > 0}
                    className="btn-ai-primary"
                >
                    {submitting ? 'Saving…' : `${confirmLabel} (${activeCount})`}
                </button>
            </div>
        </div>
    );
}
