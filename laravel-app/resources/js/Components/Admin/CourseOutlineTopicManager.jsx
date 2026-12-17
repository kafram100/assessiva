import axios from 'axios';
import { useEffect, useState } from 'react';

export default function CourseOutlineTopicManager({
    courseName,
    courses = [],
    onTopicsChanged,
}) {
    const [courseId, setCourseId] = useState(null);
    const [savedTopics, setSavedTopics] = useState([]);
    const [draftTopics, setDraftTopics] = useState([]);
    const [showEditor, setShowEditor] = useState(false);

    const [outlineText, setOutlineText] = useState('');
    const [outlineFile, setOutlineFile] = useState(null);
    const [newTopicInput, setNewTopicInput] = useState('');

    const [extracting, setExtracting] = useState(false);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState(null);
    const [statusMsg, setStatusMsg] = useState(null);

    // Sync with matching course whenever courseName changes
    useEffect(() => {
        const clean = (courseName || '').trim().toLowerCase();
        const match = (courses || []).find(
            (c) => (c.name || '').trim().toLowerCase() === clean,
        );

        if (match) {
            setCourseId(match.id);
            const topics = (match.topics || []).map((t) => t.name);
            setSavedTopics(topics);
            setDraftTopics(topics);
            setShowEditor(topics.length === 0);
            onTopicsChanged?.(topics, match.id);
        } else {
            setCourseId(null);
            setSavedTopics([]);
            setDraftTopics([]);
            setShowEditor(false);
            onTopicsChanged?.([], null);
        }
        setError(null);
        setStatusMsg(null);
    }, [courseName, courses]);

    const handleExtractOutline = async () => {
        if (!courseName?.trim()) {
            setError('Enter a course name first.');
            return;
        }
        if (!outlineText.trim() && !outlineFile) {
            setError('Upload a course outline file (.pdf, .docx, .txt) or paste the outline text.');
            return;
        }

        setExtracting(true);
        setError(null);
        setStatusMsg(null);

        try {
            const fd = new FormData();
            fd.append('course_name', courseName.trim());
            if (outlineText.trim()) {
                fd.append('outline_text', outlineText.trim());
            }
            if (outlineFile) {
                fd.append('outline_file', outlineFile);
            }

            const res = await axios.post(
                route('admin.question-bank-catalog.extract-topics'),
                fd,
                { headers: { 'Content-Type': 'multipart/form-data' } },
            );

            setCourseId(res.data.course?.id ?? courseId);
            setDraftTopics(res.data.topics || []);
            setShowEditor(true);
            setStatusMsg('Topics extracted! Review or edit them below, then click "Save Course Topics".');
        } catch (err) {
            setError(err.response?.data?.error || 'Could not extract topics from outline.');
        } finally {
            setExtracting(false);
        }
    };

    const handleSaveTopics = async () => {
        const cleaned = draftTopics
            .map((t) => t.trim())
            .filter((t, i, arr) => t !== '' && arr.findIndex((x) => x.toLowerCase() === t.toLowerCase()) === i);

        if (cleaned.length === 0) {
            setError('Add at least one topic before saving.');
            return;
        }

        if (!courseId) {
            // If course wasn't created yet, extract-topics creates it; or we can create via extract or pass up
            setError('Please extract from an outline or save questions once to create the course record first.');
            return;
        }

        setSaving(true);
        setError(null);
        setStatusMsg(null);

        try {
            const res = await axios.post(
                route('admin.question-bank-catalog.save-topics', courseId),
                { topics: cleaned },
            );
            const finalNames = (res.data.topics || []).map((t) => t.name);
            setSavedTopics(finalNames);
            setDraftTopics(finalNames);
            setShowEditor(false);
            setStatusMsg('Course topics saved!');
            onTopicsChanged?.(finalNames, courseId);
        } catch (err) {
            setError(err.response?.data?.error || 'Failed to save course topics.');
        } finally {
            setSaving(false);
        }
    };

    const addManualTopic = () => {
        const val = newTopicInput.trim();
        if (!val) return;
        if (!draftTopics.some((t) => t.toLowerCase() === val.toLowerCase())) {
            const next = [...draftTopics, val];
            setDraftTopics(next);
            if (!courseId) {
                onTopicsChanged?.(next, null);
            }
        }
        setNewTopicInput('');
    };

    const updateDraftTopic = (idx, value) => {
        const next = [...draftTopics];
        next[idx] = value;
        setDraftTopics(next);
    };

    const removeDraftTopic = (idx) => {
        const next = draftTopics.filter((_, i) => i !== idx);
        setDraftTopics(next);
    };

    if (!courseName?.trim()) {
        return null;
    }

    return (
        <div className="rounded-xl border border-theme-line bg-white/[0.03] p-4 space-y-3">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h4 className="text-sm font-semibold text-theme-strong">
                        Course Topics {savedTopics.length > 0 ? `(${savedTopics.length} saved)` : '(None saved yet)'}
                    </h4>
                    <p className="text-xs text-theme-dim">
                        Topics come from the course outline and stay saved for all future uploads.
                    </p>
                </div>
                {savedTopics.length > 0 && (
                    <button
                        type="button"
                        onClick={() => setShowEditor((v) => !v)}
                        className="text-xs font-medium text-ai-accent hover:underline"
                    >
                        {showEditor ? 'Hide topic editor' : 'Edit / Replace from Outline'}
                    </button>
                )}
            </div>

            {savedTopics.length > 0 && !showEditor && (
                <div className="flex flex-wrap gap-1.5">
                    {savedTopics.map((t) => (
                        <span
                            key={t}
                            className="rounded-full border border-ai-accent/30 bg-ai-accent/10 px-2.5 py-0.5 text-xs font-medium text-ai-accent"
                        >
                            {t}
                        </span>
                    ))}
                </div>
            )}

            {error && (
                <div className="rounded-lg border border-red-500/30 bg-red-500/10 p-2.5 text-xs text-red-400">
                    {error}
                </div>
            )}
            {statusMsg && (
                <div className="rounded-lg border border-emerald-500/30 bg-emerald-500/10 p-2.5 text-xs text-emerald-400">
                    {statusMsg}
                </div>
            )}

            {showEditor && (
                <div className="space-y-3 border-t border-theme-line pt-3">
                    <div className="grid gap-3 sm:grid-cols-2">
                        <div>
                            <label className="block text-xs font-medium text-theme-muted mb-1">
                                Upload Course Outline (.pdf, .docx, .txt)
                            </label>
                            <input
                                type="file"
                                accept=".pdf,.docx,.doc,.txt"
                                onChange={(e) => setOutlineFile(e.target.files?.[0] ?? null)}
                                className="block w-full text-xs text-theme-dim"
                            />
                        </div>
                        <div className="flex items-end">
                            <button
                                type="button"
                                onClick={handleExtractOutline}
                                disabled={extracting}
                                className="btn-ai-secondary !py-1.5 !px-3 !text-xs w-full sm:w-auto"
                            >
                                {extracting ? 'Extracting topics…' : 'Extract Topics from Outline with AI'}
                            </button>
                        </div>
                    </div>

                    <div>
                        <label className="block text-xs font-medium text-theme-muted mb-1">
                            Or paste Course Outline text
                        </label>
                        <textarea
                            rows={3}
                            value={outlineText}
                            onChange={(e) => setOutlineText(e.target.value)}
                            placeholder="Paste unit/topic list from syllabus or course outline..."
                            className="w-full rounded-lg border border-theme-line bg-theme-glass p-2 text-xs text-theme-strong"
                        />
                    </div>

                    {draftTopics.length > 0 && (
                        <div className="space-y-2">
                            <p className="text-xs font-medium text-theme-muted">
                                Review / edit extracted topics:
                            </p>
                            <div className="space-y-1.5 max-h-56 overflow-y-auto pr-1">
                                {draftTopics.map((t, idx) => (
                                    <div key={idx} className="flex items-center gap-2">
                                        <span className="text-xs text-theme-dim w-5">{idx + 1}.</span>
                                        <input
                                            type="text"
                                            value={t}
                                            onChange={(e) => updateDraftTopic(idx, e.target.value)}
                                            className="flex-1 rounded-md border border-theme-line bg-white/[0.04] px-2.5 py-1 text-xs text-theme-strong"
                                        />
                                        <button
                                            type="button"
                                            onClick={() => removeDraftTopic(idx)}
                                            className="text-xs text-red-400 hover:text-red-300 px-1.5"
                                            title="Remove topic"
                                        >
                                            ✕
                                        </button>
                                    </div>
                                ))}
                            </div>
                        </div>
                    )}

                    <div className="flex flex-wrap items-center gap-2">
                        <input
                            type="text"
                            value={newTopicInput}
                            onChange={(e) => setNewTopicInput(e.target.value)}
                            onKeyDown={(e) => {
                                if (e.key === 'Enter') {
                                    e.preventDefault();
                                    addManualTopic();
                                }
                            }}
                            placeholder="Add a topic manually..."
                            className="flex-1 min-w-[180px] rounded-md border border-theme-line bg-white/[0.04] px-2.5 py-1.5 text-xs text-theme-strong"
                        />
                        <button
                            type="button"
                            onClick={addManualTopic}
                            className="btn-ai-secondary !py-1.5 !px-3 !text-xs"
                        >
                            + Add Topic
                        </button>
                        {courseId && draftTopics.length > 0 && (
                            <button
                                type="button"
                                onClick={handleSaveTopics}
                                disabled={saving}
                                className="btn-ai-primary !py-1.5 !px-3 !text-xs"
                            >
                                {saving ? 'Saving…' : 'Save Course Topics'}
                            </button>
                        )}
                    </div>
                </div>
            )}
        </div>
    );
}
