<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CourseTopic;
use App\Models\QuestionBank;
use App\Models\User;
use App\Models\Course;
use App\Services\AiQuestionGenerationService;
use App\Services\DocumentTextExtractorService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class QuestionBankCatalogController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();
        if (! $user instanceof User || ! $user->isAdmin()) {
            abort(403, 'Access denied. Admin only.');
        }

        $base = $this->scopedBankQuery($user);

        $topicOptions = (clone $base)
            ->whereNotNull('topic')
            ->whereRaw("TRIM(topic) <> ''")
            ->select('topic')
            ->distinct()
            ->orderBy('topic')
            ->pluck('topic')
            ->map(fn (?string $t): string => trim((string) $t))
            ->unique()
            ->values()
            ->all();

        $query = (clone $base)
            ->with([
                'lecturer:id,name,username',
                'department:id,name',
                'course:id,code,name',
                'options',
            ]);

        if ($request->filled('search')) {
            $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], trim((string) $request->input('search'))).'%';
            $query->where(function (Builder $q) use ($term): void {
                $q->where('question_text', 'like', $term)
                    ->orWhere('topic', 'like', $term)
                    ->orWhereHas('course', function (Builder $cq) use ($term) {
                        $cq->where('name', 'like', $term)
                           ->orWhere('code', 'like', $term);
                    });
            });
        }

        if ($request->filled('course_id')) {
            $query->where('course_id', $request->input('course_id'));
        }

        if ($request->filled('is_active')) {
            $isActive = filter_var($request->input('is_active'), FILTER_VALIDATE_BOOLEAN);
            $query->where('is_active', $isActive);
        }

        if ($request->filled('question_type')) {
            $query->where('question_type', (string) $request->input('question_type'));
        }

        if (!$request->filled('search') && !$request->filled('course_id')) {
            $query->whereRaw('1 = 0');
        }

        $query->select('question_bank.*')
            ->selectRaw('ROW_NUMBER() OVER(PARTITION BY course_id ORDER BY id ASC) as question_number')
            ->orderByRaw('(SELECT name FROM courses WHERE courses.id = question_bank.course_id)')
            ->orderByDesc('updated_at');

        $questions = $query
            ->paginate(50)
            ->withQueryString();

        return Inertia::render('Admin/QuestionBankCatalog/Index', [
            'questions' => $questions,
            'topicOptions' => $topicOptions,
            'filters' => $request->only(['search', 'course_id', 'is_active', 'question_type']),
            'scope' => 'admin',
            'courses' => \App\Models\Course::with('topics:id,course_id,name,sort_order')
                ->orderBy('code')
                ->get(['id', 'code', 'name']),
        ]);
    }

    /**
     * @return Builder<QuestionBank>
     */
    private function scopedBankQuery(User $user): Builder
    {
        $query = QuestionBank::query();



        return $query;
    }

    public function downloadTemplate()
    {
        $csvHeader = ['Question Type', 'Question Text', 'Option A', 'Option B', 'Option C', 'Option D', 'Option E', 'Correct Answer', 'Suggested Marks'];
        $exampleRow1 = ['mcq', 'Which service is used for email?', 'Gmail', 'Excel', 'Paint', 'Calculator', '', 'A', '1'];
        $exampleRow2 = ['theory', 'Explain the process of photosynthesis.', '', '', '', '', '', 'Plants convert sunlight into energy...', '5'];

        $callback = function () use ($csvHeader, $exampleRow1, $exampleRow2) {
            $file = fopen('php://output', 'w');
            fputcsv($file, $csvHeader);
            fputcsv($file, $exampleRow1);
            fputcsv($file, $exampleRow2);
            fclose($file);
        };

        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="question_import_template.csv"',
        ];

        return response()->stream($callback, 200, $headers);
    }

    public function importForm(Request $request): Response
    {
        $courses = \App\Models\Course::query()
            ->with('topics:id,course_id,name,sort_order')
            ->select('id', 'code', 'name', 'outline_text')
            ->orderBy('name')
            ->get();

        return Inertia::render('Admin/QuestionBankCatalog/Import', [
            'courses' => $courses,
        ]);
    }

    public function importStore(Request $request): \Illuminate\Http\RedirectResponse
    {
        $request->validate([
            'course_name' => 'required|string|max:255',
            'level' => ['required', 'string', 'in:JHS 1,JHS 2,JHS 3,SHS 1,SHS 2,SHS 3,Level 100,Level 200,Level 300,Level 400,Graduate,Year 1,Year 2,Year 3,Year 4'],
            'topic' => 'nullable|string|max:255',
            'csv_file' => 'required|file|mimes:csv,txt|max:5120',
        ]);

        $file = $request->file('csv_file');
        $fileContent = file_get_contents($file->getRealPath());
        $delimiter = ',';
        if (substr_count($fileContent, "\t") > substr_count($fileContent, ',')) {
            $delimiter = "\t";
        } elseif (substr_count($fileContent, ';') > substr_count($fileContent, ',')) {
            $delimiter = ';';
        }

        $handle = fopen($file->getRealPath(), 'r');
        if ($handle === false) {
            return back()->withErrors(['csv_file' => 'Could not read the uploaded file.'])->withInput();
        }

        fgetcsv($handle, 0, $delimiter);
        $imported = 0;
        $skipped = 0;
        $user = $request->user();

        $courseName = trim((string) $request->input('course_name'));
        $course = \App\Models\Course::firstOrCreate(
            ['name' => $courseName],
            [
                'code' => strtoupper(substr(preg_replace('/[^a-zA-Z]/', '', $courseName), 0, 3)) . rand(100, 999),
                'user_id' => $user->id,
                'department_id' => $user->department_id,
            ]
        );

        while (($row = fgetcsv($handle, 0, $delimiter)) !== false) {
            if (count($row) < 3) {
                \Illuminate\Support\Facades\Log::warning('CSV Import Skipped: Row has less than 3 columns', ['row' => $row]);
                continue;
            }
            [
                $qType,
                $questionText,
                $optA,
                $optB,
                $optC,
                $optD,
                $optE,
                $correctAns,
                $marks,
            ] = array_pad($row, 9, null);

            $qType = strtolower(trim((string) ($qType ?? 'mcq')));
            $qType = str_replace([' ', '-'], '_', $qType);
            if (in_array($qType, ['multiple_choice', 'multiple_choices', 'objective'], true)) {
                $qType = 'mcq';
            }
            if (! in_array($qType, \App\Enums\QuestionType::values(), true)) {
                \Illuminate\Support\Facades\Log::warning('CSV Import Skipped: Invalid question type', ['qType' => $qType, 'row' => $row]);
                continue;
            }
            if (trim((string) ($questionText ?? '')) === '') {
                \Illuminate\Support\Facades\Log::warning('CSV Import Skipped: Empty question text', ['row' => $row]);
                continue;
            }

            $normalizedCorrect = trim((string) ($correctAns ?? ''));
            if ($qType === \App\Enums\QuestionType::Mcq->value) {
                $normalizedCorrect = strtoupper(substr($normalizedCorrect, 0, 1));
            }
            $normalizedCorrect = $normalizedCorrect !== '' ? $normalizedCorrect : null;

            // Deduplication check
            $existing = QuestionBank::where('course_id', $course->id)
                ->where('question_text', trim((string) $questionText))
                ->first();

            if ($existing) {
                \Illuminate\Support\Facades\Log::info('CSV Import Skipped: Duplicate question', ['question' => $questionText]);
                $skipped++;
                continue;
            }

            $question = QuestionBank::create([
                'course_id' => $course->id,
                'level' => $request->input('level'),
                'topic' => $request->filled('topic') ? trim((string) $request->input('topic')) : null,
                'lecturer_id' => $user->id,
                'department_id' => $user->department_id,
                'question_text' => trim((string) $questionText),
                'question_type' => $qType,
                'is_active' => true,
                'difficulty' => 'medium',
                'created_by' => $user->id,
                'correct_answer' => $normalizedCorrect,
                'suggested_marks' => max(1, (int) ($marks ?? 1)),
            ]);

            if ($qType === \App\Enums\QuestionType::Mcq->value) {
                $options = [
                    'A' => $optA,
                    'B' => $optB,
                    'C' => $optC,
                    'D' => $optD,
                    'E' => $optE,
                ];
                foreach ($options as $key => $val) {
                    $valTrimmed = trim((string) ($val ?? ''));
                    if ($valTrimmed !== '') {
                        \App\Models\QuestionOption::create([
                            'question_bank_id' => $question->id,
                            'option_key' => $key,
                            'option_text' => $valTrimmed,
                            'is_correct' => $key === $normalizedCorrect,
                        ]);
                    }
                }
            }

            $imported++;
        }

        fclose($handle);

        $msg = "{$imported} question(s) imported to the Question Bank successfully.";
        if ($skipped > 0) {
            $msg .= " {$skipped} duplicate(s) were skipped.";
        }

        return redirect()->route('admin.question-bank-catalog.index')
            ->with('success', $msg);
    }

    public function aiGenerateForm(Request $request): Response
    {
        $courses = \App\Models\Course::query()
            ->with('topics:id,course_id,name,sort_order')
            ->select('id', 'code', 'name', 'outline_text')
            ->orderBy('name')
            ->get();

        return Inertia::render('Admin/QuestionBankCatalog/AiGenerate', [
            'courses' => $courses,
        ]);
    }

    public function aiGenerateStore(Request $request, \App\Services\AiQuestionGenerationService $aiService): \Illuminate\Http\RedirectResponse
    {
        $request->validate([
            'course_name' => 'required|string|max:150',
            'educational_level' => 'nullable|in:JHS,SHS,Tertiary',
            'level' => ['required', 'string', 'in:JHS 1,JHS 2,JHS 3,SHS 1,SHS 2,SHS 3,Level 100,Level 200,Level 300,Level 400,Graduate,Year 1,Year 2,Year 3,Year 4'],
            'topic' => 'nullable|string|max:150',
            'lecture_content' => 'nullable|string|max:500000',
            'input_file' => 'nullable|file|mimes:txt,pdf,doc,docx,ppt,pptx|max:8192',
            'question_count' => 'required|integer|min:1|max:50',
            'question_types' => 'required|array|min:1',
            'question_types.*' => 'required|in:mcq,theory,fill_in,true_false,short_answer',
        ]);

        $sourceContent = trim((string) ($request->input('lecture_content') ?? ''));
        $sourceFilePath = null;
        $inputType = 'text';

        if ($request->hasFile('input_file')) {
            $file = $request->file('input_file');
            $sourceFilePath = $file->store('ai-lecture-sources');
            $inputType = strtolower((string) $file->getClientOriginalExtension());

            if (strtolower((string) $file->getClientOriginalExtension()) === 'txt') {
                $sourceContent = trim((string) file_get_contents($file->getRealPath()));
            }
        }

        if ($sourceContent === '') {
            return back()
                ->withErrors(['lecture_content' => 'Provide lecture text (or upload a text file) before generating questions.'])
                ->withInput();
        }

        $sourceContent = $aiService->sanitizeLectureContent($sourceContent);
        $user = $request->user();

        $courseName = trim((string) $request->input('course_name'));
        $course = \App\Models\Course::firstOrCreate(
            ['name' => $courseName],
            [
                'code' => strtoupper(substr(preg_replace('/[^a-zA-Z]/', '', $courseName), 0, 3)) . rand(100, 999),
                'user_id' => $user->id,
                'department_id' => $user->department_id,
            ]
        );

        $aiRequest = \App\Models\AiGenerationRequest::create([
            'lecturer_id' => $user->id,
            'source_text' => mb_substr($sourceContent, 0, 50000),
            'input_type' => $inputType,
            'source_file_path' => $sourceFilePath,
            'source_content' => $sourceContent,
            'requested_question_count' => (int) $request->input('question_count'),
            'question_types' => $request->input('question_types'),
            'difficulty' => 'mixed',
            'total_marks' => (int) $request->input('question_count'),
            'parameters' => array_merge($request->only(['topic', 'level']), ['course_id' => $course->id]),
            'status' => 'pending',
        ]);

        try {
            $generationResult = $aiService->generateQuestionsWithMetadata(
                $sourceContent,
                (int) $request->input('question_count'),
                (array) $request->input('question_types'),
                'mixed',
                (int) $request->input('question_count'),
                $request->input('topic') ?? null,
                'General Knowledge',
                null
            );

            if (!empty($generationResult['error'])) {
                $aiRequest->update([
                    'status' => 'failed',
                    'error_message' => $generationResult['error'],
                ]);
                return back()->withErrors(['ai' => $generationResult['error']]);
            }

            $questions = $generationResult['questions'];

            $aiRequest->update([
                'status' => 'completed',
                'result_payload' => $questions,
                'completed_at' => now(),
            ]);

            $generatedCount = 0;
            $skippedCount = 0;

            foreach ($questions as $q) {
                $qText = trim((string) $q['question_text']);

                // Deduplication check
                $existing = QuestionBank::where('course_id', $course->id)
                    ->where('question_text', $qText)
                    ->first();

                if ($existing) {
                    $skippedCount++;
                    continue;
                }

                $questionBank = QuestionBank::create([
                    'course_id' => $course->id,
                    'level' => $request->input('level'),
                    'topic' => $request->input('topic') ?: ($q['topic'] ?? null),
                    'lecturer_id' => $user->id,
                    'department_id' => $user->department_id,
                    'question_text' => $q['question_text'],
                    'question_type' => $q['question_type'] ?? 'mcq',
                    'difficulty' => $q['difficulty'] ?? 'medium',
                    'correct_answer' => $q['correct_answer'] ?? null,
                    'model_answer' => $q['model_answer'] ?? null,
                    'suggested_marks' => $q['suggested_marks'] ?? 1,
                    'generated_by_ai' => true,
                    'ai_confidence' => $q['ai_confidence'] ?? null,
                    'is_active' => true,
                    'created_by' => $user->id,
                    'ai_generation_request_id' => $aiRequest->id,
                ]);

                if (($q['question_type'] ?? 'mcq') === 'mcq' && ! empty($q['options'])) {
                    foreach ($q['options'] as $opt) {
                        \App\Models\QuestionOption::create([
                            'question_bank_id' => $questionBank->id,
                            'option_key' => strtoupper(substr((string) $opt['key'], 0, 1)),
                            'option_text' => $opt['text'],
                            'is_correct' => (bool) ($opt['is_correct'] ?? false),
                        ]);
                    }
                }
                
                $generatedCount++;
            }

            $msg = "{$generatedCount} question(s) generated and added to the official catalog.";
            if ($skippedCount > 0) {
                $msg .= " {$skippedCount} duplicate(s) were skipped.";
            }

            return redirect()->route('admin.question-bank-catalog.index')
                ->with('success', $msg);

        } catch (\Exception $e) {
            $aiRequest->update([
                'status' => 'failed',
                'error_message' => $e->getMessage(),
            ]);

            return back()->withErrors(['ai' => 'Failed to generate questions: '.$e->getMessage()]);
        }
    }

    public function edit(Request $request, QuestionBank $question)
    {
        $user = $request->user();

        $question->load('options', 'course');
        
        $courses = Course::query()
            ->with('topics:id,course_id,name,sort_order')
            ->orderBy('code')
            ->get(['id', 'code', 'name']);

        return Inertia::render('Admin/QuestionBankCatalog/Edit', [
            'question' => $question,
            'courses' => $courses,
        ]);
    }

    public function update(Request $request, QuestionBank $question)
    {
        $user = $request->user();

        $validated = $request->validate([
            'course_id' => 'required|exists:courses,id',
            'topic' => 'nullable|string',
            'level' => 'nullable|string',
            'question_text' => 'required|string',
            'question_type' => 'required|in:mcq,theory,short_answer,fill_in',
            'difficulty' => 'required|in:easy,medium,hard',
            'correct_answer' => 'nullable|string',
            'model_answer' => 'nullable|string',
            'options' => 'nullable|array',
            'options.*.key' => 'required|string|max:1',
            'options.*.text' => 'required|string',
            'options.*.is_correct' => 'boolean',
        ]);

        $topicName = isset($validated['topic']) ? trim((string) $validated['topic']) : null;
        $topicId = null;
        if ($topicName !== null && $topicName !== '') {
            $courseObj = Course::find($validated['course_id']);
            if ($courseObj) {
                $topicModel = $courseObj->topics()->whereRaw('LOWER(name) = ?', [mb_strtolower($topicName)])->first();
                if (! $topicModel) {
                    $topicModel = CourseTopic::create([
                        'course_id' => $courseObj->id,
                        'name' => $topicName,
                        'sort_order' => ($courseObj->topics()->max('sort_order') ?? -1) + 1,
                    ]);
                }
                $topicId = $topicModel->id;
                $topicName = $topicModel->name;
            }
        }

        $question->update([
            'course_id' => $validated['course_id'],
            'topic_id' => $topicId,
            'topic' => $topicName,
            'level' => $validated['level'] ?? null,
            'question_text' => $validated['question_text'],
            'question_type' => $validated['question_type'],
            'difficulty' => $validated['difficulty'],
            'correct_answer' => $validated['correct_answer'] ?? null,
            'model_answer' => $validated['model_answer'] ?? null,
        ]);

        if ($validated['question_type'] === 'mcq') {
            $question->options()->delete();
            if (!empty($validated['options'])) {
                foreach ($validated['options'] as $opt) {
                    $question->options()->create([
                        'option_key' => strtoupper(substr((string)$opt['key'], 0, 1)),
                        'option_text' => $opt['text'],
                        'is_correct' => (bool) ($opt['is_correct'] ?? false),
                    ]);
                }
            }
        }

        return redirect()->route('admin.question-bank-catalog.index')->with('success', 'Question updated successfully.');
    }

    public function destroy(Request $request, QuestionBank $question)
    {
        $user = $request->user();

        $question->update(['is_active' => false]);

        return back()->with('success', 'Question archived successfully.');
    }

    public function bulkDestroy(Request $request)
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['required', 'integer', 'exists:question_bank,id'],
        ]);

        $ids = array_values(array_unique(array_map('intval', $validated['ids'])));
        $deletedCount = QuestionBank::whereIn('id', $ids)->delete();

        return back()->with('success', "{$deletedCount} question(s) deleted permanently.");
    }

    public function courseTopics(Course $course): JsonResponse
    {
        $topics = $course->topics()
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'course_id', 'name', 'sort_order']);

        return response()->json([
            'course' => $course->only(['id', 'code', 'name']),
            'has_outline' => ! empty($course->outline_text),
            'topics' => $topics,
        ]);
    }

    public function extractCourseTopics(
        Request $request,
        DocumentTextExtractorService $extractor,
        AiQuestionGenerationService $aiService
    ): JsonResponse {
        $request->validate([
            'course_name' => ['required', 'string', 'max:255'],
            'outline_text' => ['nullable', 'string', 'max:200000'],
            'outline_file' => ['nullable', 'file', 'mimes:pdf,docx,doc,txt', 'max:8192'],
        ]);

        $course = $this->findOrCreateCourse($request->input('course_name'), $request->user());

        $outlineText = trim((string) ($request->input('outline_text') ?? ''));
        if ($request->hasFile('outline_file')) {
            try {
                $outlineText = $extractor->extractText($request->file('outline_file'));
            } catch (\RuntimeException $e) {
                return response()->json(['error' => $e->getMessage()], 422);
            }
        }

        if ($outlineText === '') {
            return response()->json(['error' => 'Please paste the course outline or upload a PDF/Word/TXT outline file.'], 422);
        }

        $result = $aiService->extractTopicsFromOutline($outlineText, $course->name);
        if (! empty($result['error'])) {
            return response()->json(['error' => $result['error']], 422);
        }

        $course->update(['outline_text' => $outlineText]);

        return response()->json([
            'course' => $course->only(['id', 'code', 'name']),
            'topics' => $result['topics'],
        ]);
    }

    public function saveCourseTopics(Request $request, Course $course): JsonResponse
    {
        $validated = $request->validate([
            'topics' => ['required', 'array', 'min:1'],
            'topics.*' => ['required', 'string', 'max:150'],
        ]);

        $savedTopics = $this->syncCourseTopics($course, $validated['topics']);

        return response()->json([
            'course' => $course->only(['id', 'code', 'name']),
            'topics' => $savedTopics,
        ]);
    }

    public function importPreview(
        Request $request,
        DocumentTextExtractorService $extractor,
        AiQuestionGenerationService $aiService
    ): JsonResponse {
        $request->validate([
            'course_name' => ['required', 'string', 'max:255'],
            'level' => ['required', 'string', 'max:50'],
            'topic_mode' => ['nullable', 'in:auto,single'],
            'topic' => ['nullable', 'string', 'max:150'],
            'questions_file' => ['required', 'file', 'mimes:csv,txt,pdf,docx,doc', 'max:10240'],
        ]);

        $course = $this->findOrCreateCourse($request->input('course_name'), $request->user());
        $file = $request->file('questions_file');
        $ext = strtolower((string) $file->getClientOriginalExtension());

        try {
            if ($ext === 'csv') {
                $parsed = $extractor->parseCsvQuestions($file->getRealPath());
            } else {
                $rawText = $extractor->extractText($file);
                if ($ext === 'txt' && $this->looksLikeCsv($rawText)) {
                    $parsed = $extractor->parseCsvQuestions($file->getRealPath());
                } else {
                    $aiParsed = $aiService->parseQuestionsFromDocumentText($rawText, $course->name);
                    if (! empty($aiParsed['error'])) {
                        return response()->json(['error' => $aiParsed['error']], 422);
                    }
                    $parsed = $aiParsed['questions'];
                }
            }
        } catch (\RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        if ($parsed === []) {
            return response()->json(['error' => 'No valid questions were found in the uploaded file.'], 422);
        }

        // Deduplicate against existing questions in this course
        $existingTexts = QuestionBank::where('course_id', $course->id)
            ->pluck('question_text')
            ->map(fn ($t) => mb_strtolower(trim((string) $t)))
            ->flip()
            ->all();

        $uniqueParsed = [];
        $skippedDuplicates = 0;
        foreach ($parsed as $q) {
            $key = mb_strtolower(trim((string) ($q['question_text'] ?? '')));
            if ($key === '') {
                continue;
            }
            if (isset($existingTexts[$key])) {
                $skippedDuplicates++;
                continue;
            }
            $existingTexts[$key] = true;
            $uniqueParsed[] = $q;
        }

        if ($uniqueParsed === []) {
            return response()->json([
                'error' => "All {$skippedDuplicates} question(s) in this file already exist in {$course->name}.",
            ], 422);
        }

        $topicMode = $request->input('topic_mode', 'auto');
        $savedTopics = $course->topics()->pluck('name')->all();
        $proposedNewTopics = [];

        if ($topicMode === 'single' && $request->filled('topic')) {
            $singleTopic = trim((string) $request->input('topic'));
            if (! in_array($singleTopic, $savedTopics, true)) {
                $proposedNewTopics[] = $singleTopic;
            }
            $availableTopics = array_values(array_unique(array_merge($savedTopics, [$singleTopic])));
            $previewQuestions = array_map(function ($q) use ($singleTopic) {
                return array_merge($q, [
                    'topic' => $singleTopic,
                    'confidence' => 1.0,
                    'low_confidence' => false,
                    'skip' => false,
                ]);
            }, $uniqueParsed);
        } else {
            // Auto-classify using saved topics, or propose topics from questions if course has none yet
            if ($savedTopics === []) {
                $qTexts = array_map(fn ($q) => (string) ($q['question_text'] ?? ''), $uniqueParsed);
                $proposed = $aiService->proposeTopicsFromQuestions($qTexts, $course->name);
                if (! empty($proposed['topics'])) {
                    $proposedNewTopics = $proposed['topics'];
                }
                $availableTopics = $proposedNewTopics;
            } else {
                $availableTopics = $savedTopics;
            }

            $classified = $availableTopics !== []
                ? $aiService->classifyQuestionsIntoTopics($uniqueParsed, $availableTopics, $course->name)
                : [];

            $previewQuestions = [];
            foreach ($uniqueParsed as $idx => $q) {
                $cls = $classified[$idx] ?? ['topic' => null, 'confidence' => 0.0];
                $conf = (float) ($cls['confidence'] ?? 0.0);
                $assignedTopic = $cls['topic'] ?? null;
                $previewQuestions[] = array_merge($q, [
                    'topic' => $assignedTopic,
                    'confidence' => round($conf, 2),
                    'low_confidence' => $assignedTopic === null || $conf < 0.6,
                    'skip' => false,
                ]);
            }
        }

        return response()->json([
            'course' => $course->only(['id', 'code', 'name']),
            'saved_topics' => $savedTopics,
            'proposed_new_topics' => $proposedNewTopics,
            'available_topics' => $availableTopics,
            'skipped_duplicates' => $skippedDuplicates,
            'questions' => $previewQuestions,
        ]);
    }

    public function importCommit(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'course_id' => ['required', 'integer', 'exists:courses,id'],
            'level' => ['required', 'string', 'max:50'],
            'topics' => ['nullable', 'array'],
            'topics.*' => ['required', 'string', 'max:150'],
            'questions' => ['required', 'array', 'min:1'],
        ]);

        $course = Course::findOrFail($validated['course_id']);
        $user = $request->user();

        $activeQuestions = array_values(array_filter(
            $validated['questions'],
            fn ($q) => is_array($q) && empty($q['skip'])
        ));

        if ($activeQuestions === []) {
            return response()->json(['error' => 'No questions selected to import.'], 422);
        }

        // Enforce that every non-skipped question has a real topic
        foreach ($activeQuestions as $i => $q) {
            $t = trim((string) ($q['topic'] ?? ''));
            if ($t === '' || in_array(mb_strtolower($t), ['general', 'uncategorized', 'uncategorised'], true)) {
                return response()->json([
                    'error' => 'Every question must have a valid topic before saving (row #' . ($i + 1) . ' has no topic).',
                ], 422);
            }
        }

        $topicNames = array_values(array_unique(array_merge(
            $validated['topics'] ?? [],
            array_map(fn ($q) => trim((string) $q['topic']), $activeQuestions)
        )));

        $result = $this->persistReviewedQuestions(
            $course,
            $user,
            $validated['level'],
            $topicNames,
            $activeQuestions,
            generatedByAi: false
        );

        return response()->json([
            'imported' => $result['saved'],
            'skipped' => $result['skipped'],
            'message' => "{$result['saved']} question(s) imported to {$course->name} successfully."
                . ($result['skipped'] > 0 ? " {$result['skipped']} duplicate(s) were skipped." : ''),
            'redirect' => route('admin.question-bank-catalog.index', ['course_id' => $course->id]),
        ]);
    }

    public function aiGeneratePreview(
        Request $request,
        DocumentTextExtractorService $extractor,
        AiQuestionGenerationService $aiService
    ): JsonResponse {
        $request->validate([
            'course_name' => ['required', 'string', 'max:150'],
            'level' => ['required', 'string', 'max:50'],
            'coverage_mode' => ['nullable', 'in:all_topics,single_topic'],
            'topic' => ['nullable', 'string', 'max:150'],
            'lecture_content' => ['nullable', 'string', 'max:500000'],
            'input_file' => ['nullable', 'file', 'mimes:txt,pdf,docx,doc', 'max:10240'],
            'question_count' => ['required', 'integer', 'min:1', 'max:50'],
            'question_types' => ['required', 'array', 'min:1'],
            'question_types.*' => ['required', 'in:mcq,theory,fill_in,true_false,short_answer'],
        ]);

        $sourceContent = trim((string) ($request->input('lecture_content') ?? ''));
        if ($request->hasFile('input_file')) {
            try {
                $extracted = $extractor->extractText($request->file('input_file'));
                $sourceContent = $sourceContent !== '' ? ($sourceContent . "\n\n" . $extracted) : $extracted;
            } catch (\RuntimeException $e) {
                return response()->json(['error' => $e->getMessage()], 422);
            }
        }

        if ($sourceContent === '') {
            return response()->json(['error' => 'Provide lecture notes text or upload a PDF, DOCX, or TXT file.'], 422);
        }

        $course = $this->findOrCreateCourse($request->input('course_name'), $request->user());
        $savedTopics = $course->topics()->pluck('name')->all();

        $coverageMode = $request->input('coverage_mode', 'single_topic');
        $singleTopic = trim((string) ($request->input('topic') ?? ''));

        if ($coverageMode === 'single_topic' && $singleTopic === '') {
            return response()->json(['error' => 'Please select a topic, or switch to "Cover all course topics".'], 422);
        }
        if ($coverageMode === 'all_topics' && $savedTopics === []) {
            return response()->json(['error' => 'Please extract and save the course topics from the outline first.'], 422);
        }

        $sourceContent = $aiService->sanitizeLectureContent($sourceContent);

        $generationResult = $aiService->generateQuestionsWithMetadata(
            $sourceContent,
            (int) $request->input('question_count'),
            (array) $request->input('question_types'),
            'mixed',
            (int) $request->input('question_count'),
            $coverageMode === 'single_topic' ? $singleTopic : null,
            $course->name,
            null,
            $coverageMode === 'all_topics' ? $savedTopics : null
        );

        if (! empty($generationResult['error'])) {
            return response()->json(['error' => $generationResult['error']], 422);
        }

        $topicLookup = [];
        foreach ($savedTopics as $t) {
            $topicLookup[mb_strtolower(trim($t))] = $t;
        }

        $previewQuestions = [];
        foreach ($generationResult['questions'] as $q) {
            if ($coverageMode === 'single_topic') {
                $assignedTopic = $singleTopic;
            } else {
                $rawT = trim((string) ($q['topic'] ?? ''));
                $assignedTopic = $rawT !== '' ? ($topicLookup[mb_strtolower($rawT)] ?? null) : null;
            }

            $previewQuestions[] = [
                'question_text' => (string) ($q['question_text'] ?? ''),
                'question_type' => (string) ($q['question_type'] ?? 'mcq'),
                'options' => $q['options'] ?? [],
                'correct_answer' => $q['correct_answer'] ?? null,
                'model_answer' => $q['model_answer'] ?? null,
                'marking_scheme' => $q['marking_scheme'] ?? null,
                'difficulty' => $q['difficulty'] ?? 'medium',
                'suggested_marks' => $q['suggested_marks'] ?? 1,
                'ai_confidence' => $q['ai_confidence'] ?? 0.8,
                'topic' => $assignedTopic,
                'low_confidence' => $assignedTopic === null,
                'skip' => false,
            ];
        }

        $availableTopics = array_values(array_unique(array_merge(
            $savedTopics,
            $singleTopic !== '' ? [$singleTopic] : []
        )));

        return response()->json([
            'course' => $course->only(['id', 'code', 'name']),
            'available_topics' => $availableTopics,
            'questions' => $previewQuestions,
        ]);
    }

    public function aiGenerateCommit(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'course_id' => ['required', 'integer', 'exists:courses,id'],
            'level' => ['required', 'string', 'max:50'],
            'questions' => ['required', 'array', 'min:1'],
        ]);

        $course = Course::findOrFail($validated['course_id']);
        $user = $request->user();

        $activeQuestions = array_values(array_filter(
            $validated['questions'],
            fn ($q) => is_array($q) && empty($q['skip'])
        ));

        if ($activeQuestions === []) {
            return response()->json(['error' => 'No questions selected to save.'], 422);
        }

        foreach ($activeQuestions as $i => $q) {
            $t = trim((string) ($q['topic'] ?? ''));
            if ($t === '' || in_array(mb_strtolower($t), ['general', 'uncategorized', 'uncategorised'], true)) {
                return response()->json([
                    'error' => 'Every question must have a valid topic before saving (row #' . ($i + 1) . ' has no topic).',
                ], 422);
            }
        }

        $topicNames = array_values(array_unique(array_map(
            fn ($q) => trim((string) $q['topic']),
            $activeQuestions
        )));

        $result = $this->persistReviewedQuestions(
            $course,
            $user,
            $validated['level'],
            $topicNames,
            $activeQuestions,
            generatedByAi: true
        );

        return response()->json([
            'saved' => $result['saved'],
            'skipped' => $result['skipped'],
            'message' => "{$result['saved']} AI question(s) added to {$course->name}."
                . ($result['skipped'] > 0 ? " {$result['skipped']} duplicate(s) were skipped." : ''),
            'redirect' => route('admin.question-bank-catalog.index', ['course_id' => $course->id]),
        ]);
    }

    private function findOrCreateCourse(string $courseName, User $user): Course
    {
        $cleanName = trim($courseName);
        $existing = Course::whereRaw('LOWER(name) = ?', [mb_strtolower($cleanName)])->first();
        if ($existing) {
            return $existing;
        }

        $prefix = strtoupper(substr(preg_replace('/[^a-zA-Z]/', '', $cleanName) ?: 'CRS', 0, 3));
        return Course::create([
            'name' => $cleanName,
            'code' => $prefix . rand(100, 999),
            'user_id' => $user->id,
            'department_id' => $user->department_id,
        ]);
    }

    /**
     * @param  array<int, string>  $topicNames
     * @return \Illuminate\Support\Collection<int, CourseTopic>
     */
    private function syncCourseTopics(Course $course, array $topicNames)
    {
        $cleaned = [];
        $seen = [];
        foreach ($topicNames as $raw) {
            $name = preg_replace('/\s+/', ' ', trim((string) $raw)) ?? '';
            if ($name === '') {
                continue;
            }
            $lower = mb_strtolower($name);
            if (in_array($lower, ['general', 'uncategorized', 'uncategorised'], true) || isset($seen[$lower])) {
                continue;
            }
            $seen[$lower] = true;
            $cleaned[] = \Illuminate\Support\Str::limit($name, 150, '');
        }

        return DB::transaction(function () use ($course, $cleaned) {
            $existing = $course->topics()->get()->keyBy(fn ($t) => mb_strtolower($t->name));
            $keepIds = [];

            foreach ($cleaned as $order => $name) {
                $lower = mb_strtolower($name);
                if (isset($existing[$lower])) {
                    $topic = $existing[$lower];
                    $topic->update(['name' => $name, 'sort_order' => $order]);
                } else {
                    $topic = CourseTopic::create([
                        'course_id' => $course->id,
                        'name' => $name,
                        'sort_order' => $order,
                    ]);
                }
                $keepIds[] = $topic->id;
            }

            if ($keepIds !== []) {
                $course->topics()->whereNotIn('id', $keepIds)->delete();
            }

            return $course->topics()->orderBy('sort_order')->orderBy('name')->get(['id', 'course_id', 'name', 'sort_order']);
        });
    }

    /**
     * @param  array<int, string>  $topicNames
     * @param  array<int, array<string, mixed>>  $questions
     * @return array{saved: int, skipped: int}
     */
    private function persistReviewedQuestions(
        Course $course,
        User $user,
        string $level,
        array $topicNames,
        array $questions,
        bool $generatedByAi
    ): array {
        return DB::transaction(function () use ($course, $user, $level, $topicNames, $questions, $generatedByAi) {
            $topicMap = $course->topics()->get()->keyBy(fn ($t) => mb_strtolower($t->name));
            $nextOrder = ($course->topics()->max('sort_order') ?? -1) + 1;

            foreach ($topicNames as $name) {
                $clean = preg_replace('/\s+/', ' ', trim($name)) ?? '';
                if ($clean === '') {
                    continue;
                }
                $lower = mb_strtolower($clean);
                if (! isset($topicMap[$lower])) {
                    $topicMap[$lower] = CourseTopic::create([
                        'course_id' => $course->id,
                        'name' => \Illuminate\Support\Str::limit($clean, 150, ''),
                        'sort_order' => $nextOrder++,
                    ]);
                }
            }

            $saved = 0;
            $skipped = 0;

            foreach ($questions as $q) {
                $qText = trim((string) ($q['question_text'] ?? ''));
                if ($qText === '') {
                    continue;
                }

                $exists = QuestionBank::where('course_id', $course->id)
                    ->where('question_text', $qText)
                    ->exists();
                if ($exists) {
                    $skipped++;
                    continue;
                }

                $topicClean = preg_replace('/\s+/', ' ', trim((string) ($q['topic'] ?? ''))) ?? '';
                $topicModel = $topicMap[mb_strtolower($topicClean)] ?? null;
                if (! $topicModel && $topicClean !== '') {
                    $topicModel = CourseTopic::create([
                        'course_id' => $course->id,
                        'name' => \Illuminate\Support\Str::limit($topicClean, 150, ''),
                        'sort_order' => $nextOrder++,
                    ]);
                    $topicMap[mb_strtolower($topicClean)] = $topicModel;
                }

                $qType = (string) ($q['question_type'] ?? 'mcq');
                if (! in_array($qType, \App\Enums\QuestionType::values(), true)) {
                    $qType = 'mcq';
                }

                $correctAns = isset($q['correct_answer']) ? trim((string) $q['correct_answer']) : null;
                if ($qType === 'mcq' && $correctAns !== null && $correctAns !== '') {
                    $correctAns = strtoupper(substr($correctAns, 0, 1));
                }

                $rawDiff = $q['difficulty'] ?? 'medium';
                $qb = QuestionBank::create([
                    'course_id' => $course->id,
                    'level' => $level,
                    'topic_id' => $topicModel?->id,
                    'topic' => $topicModel ? $topicModel->name : $topicClean,
                    'lecturer_id' => $user->id,
                    'department_id' => $user->department_id,
                    'question_text' => $qText,
                    'question_type' => $qType,
                    'difficulty' => in_array($rawDiff, ['easy', 'medium', 'hard'], true) ? $rawDiff : 'medium',
                    'correct_answer' => $correctAns !== '' ? $correctAns : null,
                    'model_answer' => $q['model_answer'] ?? ($qType !== 'mcq' ? $correctAns : null),
                    'marking_scheme' => $q['marking_scheme'] ?? null,
                    'suggested_marks' => max(1, (int) ($q['suggested_marks'] ?? 1)),
                    'generated_by_ai' => $generatedByAi,
                    'ai_confidence' => $q['ai_confidence'] ?? null,
                    'is_active' => true,
                    'created_by' => $user->id,
                ]);

                if ($qType === 'mcq' && ! empty($q['options']) && is_array($q['options'])) {
                    foreach ($q['options'] as $opt) {
                        $optText = trim((string) ($opt['text'] ?? ''));
                        $optKey = strtoupper(substr((string) ($opt['key'] ?? ''), 0, 1));
                        if ($optText === '' || ! in_array($optKey, ['A', 'B', 'C', 'D', 'E'], true)) {
                            continue;
                        }
                        \App\Models\QuestionOption::create([
                            'question_bank_id' => $qb->id,
                            'option_key' => $optKey,
                            'option_text' => $optText,
                            'is_correct' => (bool) ($opt['is_correct'] ?? ($optKey === $correctAns)),
                        ]);
                    }
                }

                $saved++;
            }

            return ['saved' => $saved, 'skipped' => $skipped];
        });
    }

    private function looksLikeCsv(string $text): bool
    {
        $firstLine = strtok($text, "\n") ?: '';
        return str_contains($firstLine, 'question_type') || str_contains(strtolower($firstLine), 'question type');
    }
}
