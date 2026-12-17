import CourseOutlineTopicManager from '@/Components/Admin/CourseOutlineTopicManager';
import QuestionReviewTable from '@/Components/Admin/QuestionReviewTable';
import InputError from '@/Components/InputError';
import InputLabel from '@/Components/InputLabel';
import AdminLayout from '@/Layouts/AdminLayout';
import { Head, Link, router } from '@inertiajs/react';
import axios from 'axios';
import { useState } from 'react';

const LEVEL_OPTIONS = {
    JHS: ['JHS 1', 'JHS 2', 'JHS 3'],
    SHS: ['SHS 1', 'SHS 2', 'SHS 3'],
    Tertiary: ['Level 100', 'Level 200', 'Level 300', 'Level 400', 'Graduate'],
};

const EDU_LABELS = {
    JHS: 'Junior High School',
    SHS: 'Senior High School',
    Tertiary: 'University / College',
};

export default function Import({ courses }) {
    const [courseName, setCourseName] = useState('');
    const [level, setLevel] = useState('');
    const [eduLevel, setEduLevel] = useState('');
    const [topicMode, setTopicMode] = useState('auto');
    const [singleTopic, setSingleTopic] = useState('');
    const [questionsFile, setQuestionsFile] = useState(null);

    const [courseTopics, setCourseTopics] = useState([]);
    const [previewData, setPreviewData] = useState(null);
    const [loadingPreview, setLoadingPreview] = useState(false);
    const [committing, setCommitting] = useState(false);
    const [errorMsg, setErrorMsg] = useState(null);

    const handleEduLevel = (cat) => {
        setEduLevel(cat);
        setLevel('');
    };

    const handlePreview = async (e) => {
        e.preventDefault();
        setErrorMsg(null);

        if (!courseName.trim() || !level || !questionsFile) {
            setErrorMsg('Please select a course, educational level, and questions file.');
            return;
        }
        if (topicMode === 'single' && !singleTopic.trim()) {
            setErrorMsg('Please enter or select the topic for this upload.');
            return;
        }

        setLoadingPreview(true);
        try {
            const fd = new FormData();
            fd.append('course_name', courseName.trim());
            fd.append('level', level);
            fd.append('topic_mode', topicMode);
            if (topicMode === 'single') {
                fd.append('topic', singleTopic.trim());
            }
            fd.append('questions_file', questionsFile);

            const res = await axios.post(
                route('admin.question-bank-catalog.import.preview'),
                fd,
                { headers: { 'Content-Type': 'multipart/form-data' } },
            );

            setPreviewData(res.data);
        } catch (err) {
            setErrorMsg(
                err.response?.data?.error ||
                    err.response?.data?.message ||
                    'Failed to process the uploaded file.',
            );
        } finally {
            setLoadingPreview(false);
        }
    };

    const handleCommit = async () => {
        if (!previewData) return;
        setCommitting(true);
        setErrorMsg(null);
        try {
            const res = await axios.post(
                route('admin.question-bank-catalog.import.commit'),
                {
                    course_id: previewData.course.id,
                    level,
                    topics: previewData.available_topics || [],
                    questions: previewData.questions,
                },
            );
            router.visit(res.data.redirect || route('admin.question-bank-catalog.index'));
        } catch (err) {
            setErrorMsg(err.response?.data?.error || 'Failed to save imported questions.');
            setCommitting(false);
        }
    };

    const addTopicToPreview = (newTopic) => {
        if (!previewData) return;
        const existing = previewData.available_topics || [];
        if (!existing.some((t) => t.toLowerCase() === newTopic.toLowerCase())) {
            setPreviewData({
                ...previewData,
                available_topics: [...existing, newTopic],
            });
        }
    };

    return (
        <AdminLayout
            header={
                <h2 className="truncate text-base font-semibold leading-tight text-theme-strong sm:text-xl">
                    Import Questions to Bank
                </h2>
            }
        >
            <Head title="Import questions" />

            <div className="py-8">
                <div className="mx-auto max-w-4xl space-y-6 px-4 sm:px-6 lg:px-8">
                    <Link
                        href={route('admin.question-bank-catalog.index')}
                        className="inline-flex items-center gap-1.5 text-sm text-theme-dim hover:text-theme-strong transition-colors"
                    >
                        <svg className="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M15 19l-7-7 7-7" />
                        </svg>
                        Back to catalog
                    </Link>

                    <div className="rounded-md border border-indigo-500/30 bg-indigo-500/10 p-4 text-sm text-theme-strong">
                        <div className="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
                            <div>
                                <p className="font-semibold">Supported Formats: PDF, Word (.docx), CSV, and TXT</p>
                                <p className="mt-1 text-xs text-theme-dim">
                                    Upload a past paper or question sheet in PDF/Word, or use the structured CSV template.
                                    AI will extract the questions and match each one to your course topics for your review before saving.
                                </p>
                            </div>
                            <a
                                href={route('admin.question-bank-catalog.import.template')}
                                className="inline-flex shrink-0 items-center gap-2 rounded-md border border-theme-line bg-white/10 px-3 py-2 text-xs font-medium text-theme-strong hover:bg-white/20"
                                download
                            >
                                <svg className="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4" />
                                </svg>
                                CSV Template
                            </a>
                        </div>
                    </div>

                    {errorMsg && (
                        <div className="rounded-lg border border-red-500/40 bg-red-500/10 p-3.5 text-sm text-red-400">
                            {errorMsg}
                        </div>
                    )}

                    {!previewData ? (
                        <div className="border border-theme-line bg-theme-glass p-6 shadow sm:rounded-lg">
                            <form onSubmit={handlePreview} className="space-y-6">
                                <div>
                                    <InputLabel htmlFor="course_name" value="Course Name" />
                                    <input
                                        id="course_name"
                                        list="course_list"
                                        className="mt-1 block w-full rounded-md border border-theme-line bg-white/[0.04] p-2 text-sm text-theme-strong"
                                        value={courseName}
                                        onChange={(e) => setCourseName(e.target.value)}
                                        placeholder="Enter or select a course"
                                        required
                                    />
                                    <datalist id="course_list">
                                        {courses.map((c) => (
                                            <option key={c.id} value={c.name} />
                                        ))}
                                    </datalist>
                                </div>

                                <CourseOutlineTopicManager
                                    courseName={courseName}
                                    courses={courses}
                                    onTopicsChanged={(topics) => setCourseTopics(topics)}
                                />

                                <div>
                                    <InputLabel value="Educational Level" />
                                    <div className="mt-2 grid grid-cols-3 gap-2">
                                        {Object.keys(LEVEL_OPTIONS).map((cat) => (
                                            <button
                                                key={cat}
                                                type="button"
                                                onClick={() => handleEduLevel(cat)}
                                                className={`rounded-xl border-2 px-2 py-3 text-center transition-all ${
                                                    eduLevel === cat
                                                        ? 'border-ai-accent bg-ai-accent/10 font-semibold text-ai-accent shadow-sm'
                                                        : 'border-theme-line bg-white/[0.04] text-theme-muted hover:border-ai-accent/40 hover:text-theme-strong'
                                                }`}
                                            >
                                                <div className="text-sm font-bold">{cat}</div>
                                                <div className="mt-0.5 text-[10px] leading-tight opacity-70">
                                                    {EDU_LABELS[cat]}
                                                </div>
                                            </button>
                                        ))}
                                    </div>

                                    {eduLevel && (
                                        <div className="mt-3">
                                            <p className="mb-2 text-xs font-semibold uppercase tracking-wide text-ai-muted">
                                                Select specific {eduLevel} level
                                            </p>
                                            <div className="flex flex-wrap gap-2">
                                                {LEVEL_OPTIONS[eduLevel].map((lv) => (
                                                    <button
                                                        key={lv}
                                                        type="button"
                                                        onClick={() => setLevel(lv)}
                                                        className={`rounded-lg border px-4 py-2 text-sm font-medium transition-all ${
                                                            level === lv
                                                                ? 'border-ai-accent bg-ai-accent text-white shadow-md'
                                                                : 'border-theme-line bg-white/[0.04] text-theme-muted hover:border-ai-accent/40 hover:text-theme-strong'
                                                        }`}
                                                    >
                                                        {lv}
                                                    </button>
                                                ))}
                                            </div>
                                        </div>
                                    )}
                                </div>

                                <div className="space-y-3">
                                    <InputLabel value="Topic Assignment" />
                                    <div className="flex flex-wrap gap-4 text-sm text-theme-strong">
                                        <label className="inline-flex items-center gap-2 cursor-pointer">
                                            <input
                                                type="radio"
                                                name="topic_mode"
                                                value="auto"
                                                checked={topicMode === 'auto'}
                                                onChange={() => setTopicMode('auto')}
                                            />
                                            <span>Auto-match each question to course topics (AI)</span>
                                        </label>
                                        <label className="inline-flex items-center gap-2 cursor-pointer">
                                            <input
                                                type="radio"
                                                name="topic_mode"
                                                value="single"
                                                checked={topicMode === 'single'}
                                                onChange={() => setTopicMode('single')}
                                            />
                                            <span>Assign all questions in this file to one topic</span>
                                        </label>
                                    </div>

                                    {topicMode === 'single' && (
                                        <div>
                                            <input
                                                type="text"
                                                list="saved_topics_datalist"
                                                value={singleTopic}
                                                onChange={(e) => setSingleTopic(e.target.value)}
                                                placeholder="Select or enter topic name..."
                                                className="block w-full rounded-md border border-theme-line bg-white/[0.04] p-2 text-sm text-theme-strong"
                                                required
                                            />
                                            <datalist id="saved_topics_datalist">
                                                {courseTopics.map((t) => (
                                                    <option key={t} value={t} />
                                                ))}
                                            </datalist>
                                        </div>
                                    )}
                                </div>

                                <div>
                                    <InputLabel htmlFor="questions_file" value="Questions File (.pdf, .docx, .csv, .txt)" />
                                    <input
                                        id="questions_file"
                                        type="file"
                                        accept=".pdf,.docx,.doc,.csv,.txt"
                                        className="mt-1 block w-full text-sm text-theme-dim"
                                        onChange={(e) => setQuestionsFile(e.target.files?.[0] ?? null)}
                                        required
                                    />
                                </div>

                                <div className="flex justify-end">
                                    <button
                                        type="submit"
                                        className="btn-ai-primary w-full sm:w-auto"
                                        disabled={loadingPreview}
                                    >
                                        {loadingPreview ? 'Scanning & Matching Topics…' : 'Scan & Preview Questions'}
                                    </button>
                                </div>
                            </form>
                        </div>
                    ) : (
                        <div className="space-y-4">
                            {previewData.skipped_duplicates > 0 && (
                                <div className="rounded-lg border border-indigo-500/30 bg-indigo-500/10 p-3 text-xs text-indigo-300">
                                    {previewData.skipped_duplicates} duplicate question(s) already in {previewData.course.name} were automatically skipped.
                                </div>
                            )}
                            <QuestionReviewTable
                                questions={previewData.questions}
                                availableTopics={previewData.available_topics || []}
                                onChangeQuestions={(next) => setPreviewData({ ...previewData, questions: next })}
                                onAddTopic={addTopicToPreview}
                                onConfirm={handleCommit}
                                onCancel={() => setPreviewData(null)}
                                submitting={committing}
                                confirmLabel="Confirm & Import Questions"
                            />
                        </div>
                    )}
                </div>
            </div>
        </AdminLayout>
    );
}
