import AiGenerationLoadingOverlay from '@/Components/Ai/AiGenerationLoadingOverlay';
import CourseOutlineTopicManager from '@/Components/Admin/CourseOutlineTopicManager';
import QuestionReviewTable from '@/Components/Admin/QuestionReviewTable';
import AdminLayout from '@/Layouts/AdminLayout';
import InputLabel from '@/Components/InputLabel';
import { Head, Link, router } from '@inertiajs/react';
import axios from 'axios';
import { useState } from 'react';

const MAX_LECTURE_CHARS = 500_000;

export default function AiGenerate({ courses }) {
    const [courseName, setCourseName] = useState('');
    const [educationalLevel, setEducationalLevel] = useState('');
    const [level, setLevel] = useState('');
    const [coverageMode, setCoverageMode] = useState('all_topics');
    const [topic, setTopic] = useState('');
    const [lectureContent, setLectureContent] = useState('');
    const [inputFile, setInputFile] = useState(null);
    const [questionCount, setQuestionCount] = useState(10);
    const [questionTypes, setQuestionTypes] = useState(['mcq']);

    const [courseTopics, setCourseTopics] = useState([]);
    const [previewData, setPreviewData] = useState(null);
    const [processing, setProcessing] = useState(false);
    const [committing, setCommitting] = useState(false);
    const [errorMsg, setErrorMsg] = useState(null);

    const levelOptions = {
        JHS: ['JHS 1', 'JHS 2', 'JHS 3'],
        SHS: ['SHS 1', 'SHS 2', 'SHS 3'],
        Tertiary: ['Level 100', 'Level 200', 'Level 300', 'Level 400', 'Graduate'],
    };

    const toggleType = (t) => {
        if (questionTypes.includes(t)) {
            setQuestionTypes(questionTypes.filter((x) => x !== t));
        } else {
            setQuestionTypes([...questionTypes, t]);
        }
    };

    const handleTopicsChanged = (topics) => {
        setCourseTopics(topics);
        if (topics.length === 0) {
            setCoverageMode('single_topic');
        }
    };

    const handlePreview = async (e) => {
        e.preventDefault();
        setErrorMsg(null);

        if (!courseName.trim() || !level) {
            setErrorMsg('Please select a course name and specific level.');
            return;
        }
        if (coverageMode === 'single_topic' && !topic.trim()) {
            setErrorMsg('Please select or enter a topic, or switch to "Cover all saved course topics".');
            return;
        }
        if (coverageMode === 'all_topics' && courseTopics.length === 0) {
            setErrorMsg('Save the course topics from the outline first before generating across all topics.');
            return;
        }
        if (questionTypes.length === 0) {
            setErrorMsg('Select at least one question type.');
            return;
        }

        setProcessing(true);
        try {
            const fd = new FormData();
            fd.append('course_name', courseName.trim());
            fd.append('level', level);
            fd.append('coverage_mode', coverageMode);
            if (coverageMode === 'single_topic') {
                fd.append('topic', topic.trim());
            }
            if (lectureContent.trim()) {
                fd.append('lecture_content', lectureContent.trim());
            }
            if (inputFile) {
                fd.append('input_file', inputFile);
            }
            fd.append('question_count', String(questionCount));
            questionTypes.forEach((qt) => fd.append('question_types[]', qt));

            const res = await axios.post(
                route('admin.question-bank-catalog.ai-generate.preview'),
                fd,
                { headers: { 'Content-Type': 'multipart/form-data' } },
            );
            setPreviewData(res.data);
        } catch (err) {
            setErrorMsg(
                err.response?.data?.error ||
                    err.response?.data?.message ||
                    'Failed to generate questions.',
            );
        } finally {
            setProcessing(false);
        }
    };

    const handleCommit = async () => {
        if (!previewData) return;
        setCommitting(true);
        setErrorMsg(null);
        try {
            const res = await axios.post(
                route('admin.question-bank-catalog.ai-generate.commit'),
                {
                    course_id: previewData.course.id,
                    level,
                    questions: previewData.questions,
                },
            );
            router.visit(res.data.redirect || route('admin.question-bank-catalog.index'));
        } catch (err) {
            setErrorMsg(err.response?.data?.error || 'Failed to save generated questions.');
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

    const lectureLen = (lectureContent || '').length;
    const lectureNearLimit = lectureLen > MAX_LECTURE_CHARS * 0.9;

    const types = [
        { v: 'mcq', label: 'MCQ' },
        { v: 'fill_in', label: 'Fill in' },
        { v: 'short_answer', label: 'Short answer' },
        { v: 'theory', label: 'Theory' },
    ];

    return (
        <AdminLayout
            header={
                <h2 className="truncate text-base font-semibold leading-tight text-theme-strong sm:text-xl">
                    AI Question Generation
                </h2>
            }
        >
            <Head title="AI generate" />

            <AiGenerationLoadingOverlay show={processing} />

            <div className="py-8">
                <div className="mx-auto max-w-4xl px-4 sm:px-6 lg:px-8 space-y-6">
                    <Link
                        href={route('admin.question-bank-catalog.index')}
                        className="inline-flex items-center gap-1.5 text-sm text-theme-dim hover:text-theme-strong transition-colors"
                    >
                        <svg className="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M15 19l-7-7 7-7" />
                        </svg>
                        Back to catalog
                    </Link>

                    {errorMsg && (
                        <div role="alert" className="rounded-md border border-red-500/40 bg-red-500/10 p-3 text-sm text-red-400">
                            {errorMsg}
                        </div>
                    )}

                    {!previewData ? (
                        <form
                            onSubmit={handlePreview}
                            aria-busy={processing}
                            className="space-y-6 rounded-lg border border-theme-line bg-theme-glass p-6 shadow"
                        >
                            <div className="grid gap-4 sm:grid-cols-2">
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

                                <div>
                                    <InputLabel htmlFor="educational_level" value="Educational Level" />
                                    <select
                                        id="educational_level"
                                        className="mt-1 block w-full rounded-md border border-theme-line bg-white/[0.04] p-2 text-sm text-theme-strong"
                                        value={educationalLevel}
                                        onChange={(e) => {
                                            setEducationalLevel(e.target.value);
                                            setLevel('');
                                        }}
                                        required
                                    >
                                        <option value="">Select education level</option>
                                        <option value="JHS">JHS (Junior High School)</option>
                                        <option value="SHS">SHS (Senior High School)</option>
                                        <option value="Tertiary">Tertiary (University / College)</option>
                                    </select>
                                </div>
                            </div>

                            {educationalLevel && (
                                <div>
                                    <InputLabel htmlFor="level" value="Specific Level / Class" />
                                    <select
                                        id="level"
                                        className="mt-1 block w-full rounded-md border border-theme-line bg-white/[0.04] p-2 text-sm text-theme-strong"
                                        value={level}
                                        onChange={(e) => setLevel(e.target.value)}
                                        required
                                    >
                                        <option value="">Select specific level</option>
                                        {(levelOptions[educationalLevel] || []).map((lv) => (
                                            <option key={lv} value={lv}>
                                                {lv}
                                            </option>
                                        ))}
                                    </select>
                                </div>
                            )}

                            <CourseOutlineTopicManager
                                courseName={courseName}
                                courses={courses}
                                onTopicsChanged={handleTopicsChanged}
                            />

                            <div className="space-y-3">
                                <InputLabel value="Topic Coverage" />
                                <div className="flex flex-wrap gap-4 text-sm text-theme-strong">
                                    <label className="inline-flex items-center gap-2 cursor-pointer">
                                        <input
                                            type="radio"
                                            name="coverage_mode"
                                            value="all_topics"
                                            checked={coverageMode === 'all_topics'}
                                            disabled={courseTopics.length === 0}
                                            onChange={() => setCoverageMode('all_topics')}
                                        />
                                        <span className={courseTopics.length === 0 ? 'opacity-50' : ''}>
                                            Cover all saved course topics ({courseTopics.length})
                                        </span>
                                    </label>
                                    <label className="inline-flex items-center gap-2 cursor-pointer">
                                        <input
                                            type="radio"
                                            name="coverage_mode"
                                            value="single_topic"
                                            checked={coverageMode === 'single_topic'}
                                            onChange={() => setCoverageMode('single_topic')}
                                        />
                                        <span>Generate for one specific topic</span>
                                    </label>
                                </div>

                                {coverageMode === 'single_topic' && (
                                    <div>
                                        {courseTopics.length > 0 ? (
                                            <select
                                                value={topic}
                                                onChange={(e) => setTopic(e.target.value)}
                                                className="mt-1 block w-full rounded-md border border-theme-line bg-ai-navy-900/80 p-2 text-sm text-theme-strong"
                                                required
                                            >
                                                <option value="">Select a topic from the course outline...</option>
                                                {courseTopics.map((t) => (
                                                    <option key={t} value={t}>
                                                        {t}
                                                    </option>
                                                ))}
                                            </select>
                                        ) : (
                                            <input
                                                id="topic"
                                                type="text"
                                                value={topic}
                                                onChange={(e) => setTopic(e.target.value)}
                                                placeholder="Enter topic name (or extract topics from outline above)"
                                                className="mt-1 block w-full rounded-md border border-theme-line bg-white/[0.04] p-2 text-sm text-theme-strong"
                                                required
                                            />
                                        )}
                                    </div>
                                )}
                            </div>

                            <div>
                                <div className="flex flex-wrap items-baseline justify-between gap-2">
                                    <InputLabel
                                        htmlFor="lecture_content"
                                        value="Course Manual / Lecture Notes (text)"
                                    />
                                    <span
                                        className={`text-xs tabular-nums ${
                                            lectureNearLimit ? 'text-amber-400' : 'text-theme-dim'
                                        }`}
                                    >
                                        {lectureLen.toLocaleString()} / {MAX_LECTURE_CHARS.toLocaleString()} chars
                                    </span>
                                </div>
                                <textarea
                                    id="lecture_content"
                                    rows={8}
                                    maxLength={MAX_LECTURE_CHARS}
                                    value={lectureContent}
                                    onChange={(e) => setLectureContent(e.target.value)}
                                    className="mt-2 block w-full resize-y rounded-md border border-theme-line bg-theme-glass px-3 py-2 text-sm text-theme-strong focus:border-indigo-500 focus:ring-indigo-500"
                                    placeholder="Paste lecture notes or scheme of work here…"
                                />
                            </div>

                            <div>
                                <InputLabel htmlFor="input_file" value="Or upload source file (.pdf, .docx, .txt)" />
                                <input
                                    id="input_file"
                                    type="file"
                                    accept=".txt,.pdf,.docx,.doc"
                                    onChange={(e) => setInputFile(e.target.files?.[0] ?? null)}
                                    className="mt-1 block w-full text-sm text-theme-dim"
                                />
                            </div>

                            <div>
                                <InputLabel htmlFor="question_count" value="Number of questions" />
                                <input
                                    id="question_count"
                                    type="number"
                                    min={1}
                                    max={50}
                                    value={questionCount}
                                    onChange={(e) => setQuestionCount(Number(e.target.value))}
                                    className="mt-1 block w-full rounded-md border border-theme-line bg-white/[0.04] p-2 text-sm text-theme-strong"
                                    required
                                />
                            </div>

                            <div>
                                <span className="block text-sm font-medium text-theme-muted">Question types</span>
                                <div className="mt-2 flex flex-wrap gap-3">
                                    {types.map((t) => (
                                        <label
                                            key={t.v}
                                            className="inline-flex items-center gap-2 text-sm text-theme-strong"
                                        >
                                            <input
                                                type="checkbox"
                                                checked={questionTypes.includes(t.v)}
                                                onChange={() => toggleType(t.v)}
                                            />
                                            {t.label}
                                        </label>
                                    ))}
                                </div>
                            </div>

                            <div className="flex justify-end pt-4">
                                <button type="submit" className="btn-ai-primary" disabled={processing}>
                                    {processing ? 'Generating…' : 'Generate & Preview Questions'}
                                </button>
                            </div>
                        </form>
                    ) : (
                        <QuestionReviewTable
                            questions={previewData.questions}
                            availableTopics={previewData.available_topics || []}
                            onChangeQuestions={(next) => setPreviewData({ ...previewData, questions: next })}
                            onAddTopic={addTopicToPreview}
                            onConfirm={handleCommit}
                            onCancel={() => setPreviewData(null)}
                            submitting={committing}
                            confirmLabel="Confirm & Save AI Questions"
                        />
                    )}
                </div>
            </div>
        </AdminLayout>
    );
}
