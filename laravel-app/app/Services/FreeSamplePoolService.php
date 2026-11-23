<?php

namespace App\Services;

use App\Models\QuestionBank;
use App\Models\QuestionOption;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class FreeSamplePoolService
{
    public const TARGET_MCQS = 10;
    public const TARGET_THEORY = 5;
    public const TARGET_FILL_IN = 5;
    public const TOTAL_POOL_SIZE = 20;

    /**
     * Ensure that exactly 20 sample questions (10 MCQ, 5 Theory, 5 Fill-in) are marked/seeded.
     */
    public function ensurePoolExists(bool $refresh = false): void
    {
        if ($refresh) {
            QuestionBank::where('is_free_sample', true)->update(['is_free_sample' => false]);
        }

        $this->ensureMcqSamplePool();
        $this->ensureTheorySamplePool();
        $this->ensureFillInSamplePool();
    }

    /**
     * Retrieve sample questions for a free tier practice session.
     */
    public function getSampleQuestions(string $questionTypeParam = 'all', int $count = 20): Collection
    {
        $this->ensurePoolExists();

        $types = match ($questionTypeParam) {
            'mcqs' => ['mcq'],
            'theory' => ['theory', 'short_answer'],
            'fill_in' => ['fill_in'],
            'mcqs_theory' => ['mcq', 'theory', 'short_answer'],
            'mcqs_fill_in' => ['mcq', 'fill_in'],
            'theory_fill_in' => ['theory', 'short_answer', 'fill_in'],
            default => ['mcq', 'theory', 'short_answer', 'fill_in'],
        };

        $baseQuery = QuestionBank::query()
            ->where('is_active', true)
            ->where('is_free_sample', true)
            ->whereIn('question_type', $types)
            ->with('options');

        $pool = $baseQuery->get();

        if ($pool->isEmpty()) {
            return collect();
        }

        // Deterministic or stable shuffle so repeat attempts within the free tier feel consistent
        // If question type is 'all', distribute across available types up to $count
        if ($questionTypeParam === 'all' || in_array($questionTypeParam, ['mcqs_theory', 'mcqs_fill_in', 'theory_fill_in'])) {
            $mcqs = $pool->where('question_type', 'mcq')->values();
            $theories = $pool->whereIn('question_type', ['theory', 'short_answer'])->values();
            $fillIns = $pool->where('question_type', 'fill_in')->values();

            $collected = collect();

            if ($count >= 20) {
                $collected = $mcqs->take(10)
                    ->concat($theories->take(5))
                    ->concat($fillIns->take(5));
            } else {
                // Proportional balance based on 10 : 5 : 5 (2:1:1)
                $mcqTarget = (int) round($count * 0.5);
                $theoryTarget = (int) round($count * 0.25);
                $fillInTarget = max(1, $count - $mcqTarget - $theoryTarget);

                $collected = $mcqs->take($mcqTarget)
                    ->concat($theories->take($theoryTarget))
                    ->concat($fillIns->take($fillInTarget));

                if ($collected->count() < $count) {
                    $remaining = $pool->whereNotIn('id', $collected->pluck('id'));
                    $collected = $collected->concat($remaining->take($count - $collected->count()));
                }
            }

            // If count exceeds total pool, cycle from available collected questions
            if ($collected->count() < $count && $collected->isNotEmpty()) {
                $baseCollected = $collected->values();
                while ($collected->count() < $count) {
                    $needed = $count - $collected->count();
                    $collected = $collected->concat($baseCollected->take($needed));
                }
            }

            return $collected->shuffle()->take($count)->values();
        }

        // Single question type requested (e.g. mcqs, theory, fill_in)
        $result = $pool->shuffle();
        if ($count > $result->count() && $result->isNotEmpty()) {
            $baseItems = $result->values();
            while ($result->count() < $count) {
                $needed = $count - $result->count();
                $result = $result->concat($baseItems->take($needed));
            }
        }

        return $result->take($count)->values();
    }

    /**
     * Ensure 10 MCQs are active in the sample pool.
     */
    private function ensureMcqSamplePool(): void
    {
        $currentCount = QuestionBank::where('is_active', true)
            ->where('is_free_sample', true)
            ->where('question_type', 'mcq')
            ->count();

        if ($currentCount >= self::TARGET_MCQS) {
            return;
        }

        $needed = self::TARGET_MCQS - $currentCount;

        // Try picking from existing active MCQs in the database first
        $candidates = QuestionBank::where('is_active', true)
            ->where('is_free_sample', false)
            ->where('question_type', 'mcq')
            ->has('options')
            ->inRandomOrder()
            ->limit($needed)
            ->get();

        foreach ($candidates as $c) {
            $c->is_free_sample = true;
            $c->save();
            $needed--;
        }

        // If shortfall remains, seed standard educational sample MCQs
        if ($needed > 0) {
            $this->seedFallbackMcqs($needed);
        }
    }

    /**
     * Ensure 5 Theory questions are active in the sample pool.
     */
    private function ensureTheorySamplePool(): void
    {
        $currentCount = QuestionBank::where('is_active', true)
            ->where('is_free_sample', true)
            ->whereIn('question_type', ['theory', 'short_answer'])
            ->count();

        if ($currentCount >= self::TARGET_THEORY) {
            return;
        }

        $needed = self::TARGET_THEORY - $currentCount;

        // Try picking from existing active theory questions in the database
        $candidates = QuestionBank::where('is_active', true)
            ->where('is_free_sample', false)
            ->whereIn('question_type', ['theory', 'short_answer'])
            ->inRandomOrder()
            ->limit($needed)
            ->get();

        foreach ($candidates as $c) {
            $c->is_free_sample = true;
            $c->save();
            $needed--;
        }

        if ($needed > 0) {
            $this->seedFallbackTheories($needed);
        }
    }

    /**
     * Ensure 5 Fill-in questions are active in the sample pool.
     */
    private function ensureFillInSamplePool(): void
    {
        $currentCount = QuestionBank::where('is_active', true)
            ->where('is_free_sample', true)
            ->where('question_type', 'fill_in')
            ->count();

        if ($currentCount >= self::TARGET_FILL_IN) {
            return;
        }

        $needed = self::TARGET_FILL_IN - $currentCount;

        // Try picking from existing active fill_in questions
        $candidates = QuestionBank::where('is_active', true)
            ->where('is_free_sample', false)
            ->where('question_type', 'fill_in')
            ->inRandomOrder()
            ->limit($needed)
            ->get();

        foreach ($candidates as $c) {
            $c->is_free_sample = true;
            $c->save();
            $needed--;
        }

        if ($needed > 0) {
            $this->seedFallbackFillIns($needed);
        }
    }

    private function getCreatorUserId(): ?int
    {
        return User::where('role', 'super_admin')->value('id') ?? User::first()?->id ?? 1;
    }

    private function seedFallbackMcqs(int $needed): void
    {
        $creatorId = $this->getCreatorUserId();

        $fallbacks = [
            [
                'topic' => 'General Academic & Digital Skills',
                'question_text' => 'What is the primary function of the Central Processing Unit (CPU) in a computer?',
                'options' => [
                    ['A', 'Executing instructions and processing data', true],
                    ['B', 'Storing permanent files and operating systems', false],
                    ['C', 'Managing power delivery to external devices', false],
                    ['D', 'Displaying visual output on the monitor', false],
                ],
                'correct_answer' => 'A',
            ],
            [
                'topic' => 'Academic Research Methods',
                'question_text' => 'In academic research, what does the "peer review" process signify?',
                'options' => [
                    ['A', 'Evaluation of scholarly work by fellow experts in the same field', true],
                    ['B', 'Proofreading a manuscript for spelling and grammar errors only', false],
                    ['C', 'Public voting by university students on a thesis', false],
                    ['D', 'Automated plagiarism scanning by university software', false],
                ],
                'correct_answer' => 'A',
            ],
            [
                'topic' => 'Effective Learning Strategies',
                'question_text' => 'Which study technique involves testing yourself on material over spaced intervals?',
                'options' => [
                    ['A', 'Spaced retrieval practice', true],
                    ['B', 'Passive highlighting', false],
                    ['C', 'Overnight mass cramming', false],
                    ['D', 'Verbatim transcription', false],
                ],
                'correct_answer' => 'A',
            ],
            [
                'topic' => 'Cybersecurity & Data Privacy',
                'question_text' => 'What is the primary benefit of enabling Two-Factor Authentication (2FA) on your student account?',
                'options' => [
                    ['A', 'Adds an extra layer of security beyond just your password', true],
                    ['B', 'Speeds up your internet browsing connection', false],
                    ['C', 'Automatically updates your software programs', false],
                    ['D', 'Allows multiple students to share one login', false],
                ],
                'correct_answer' => 'A',
            ],
            [
                'topic' => 'Scientific Inquiry',
                'question_text' => 'In scientific methodology, a clear, testable, and falsifiable proposition is referred to as a:',
                'options' => [
                    ['A', 'Hypothesis', true],
                    ['B', 'Paradigm', false],
                    ['C', 'Anecdote', false],
                    ['D', 'Conclusion', false],
                ],
                'correct_answer' => 'A',
            ],
            [
                'topic' => 'Critical Thinking & Logic',
                'question_text' => 'Which logical fallacy occurs when someone attacks their opponent\'s personal character instead of their argument?',
                'options' => [
                    ['A', 'Ad Hominem', true],
                    ['B', 'Straw Man', false],
                    ['C', 'Slippery Slope', false],
                    ['D', 'False Dilemma', false],
                ],
                'correct_answer' => 'A',
            ],
            [
                'topic' => 'Academic Integrity',
                'question_text' => 'Submitting someone else\'s intellectual work or words as your own without proper citation is called:',
                'options' => [
                    ['A', 'Plagiarism', true],
                    ['B', 'Paraphrasing', false],
                    ['C', 'Peer evaluation', false],
                    ['D', 'Synthesis', false],
                ],
                'correct_answer' => 'A',
            ],
            [
                'topic' => 'Information Literacy',
                'question_text' => 'When evaluating online information sources for academic work, what does the CRAAP test evaluate?',
                'options' => [
                    ['A', 'Currency, Relevance, Authority, Accuracy, and Purpose', true],
                    ['B', 'Creativity, Readability, Aesthetics, Analytics, and Printing', false],
                    ['C', 'Citations, References, Authors, Algorithms, and Publishing', false],
                    ['D', 'Clarity, Review, Access, Affordability, and Plagiarism', false],
                ],
                'correct_answer' => 'A',
            ],
            [
                'topic' => 'Time Management & Productivity',
                'question_text' => 'In time management, the "Eisenhower Matrix" categorizes tasks according to which two criteria?',
                'options' => [
                    ['A', 'Urgency and Importance', true],
                    ['B', 'Difficulty and Duration', false],
                    ['C', 'Cost and Resources', false],
                    ['D', 'Personal Interest and Deadline', false],
                ],
                'correct_answer' => 'A',
            ],
            [
                'topic' => 'Communication & Presentation',
                'question_text' => 'Which of the following is considered an essential element of effective verbal presentation?',
                'options' => [
                    ['A', 'Maintaining appropriate eye contact and steady pacing', true],
                    ['B', 'Reading every word directly from detailed slides', false],
                    ['C', 'Speaking as fast as possible to cover all points', false],
                    ['D', 'Avoiding audience interaction entirely', false],
                ],
                'correct_answer' => 'A',
            ],
        ];

        foreach (array_slice($fallbacks, 0, $needed) as $fb) {
            $q = QuestionBank::create([
                'created_by' => $creatorId,
                'lecturer_id' => $creatorId,
                'topic' => $fb['topic'],
                'level' => '100',
                'question_text' => $fb['question_text'],
                'question_type' => 'mcq',
                'difficulty' => 'easy',
                'correct_answer' => $fb['correct_answer'],
                'suggested_marks' => 1,
                'is_active' => true,
                'is_free_sample' => true,
            ]);

            foreach ($fb['options'] as [$key, $text, $isCorrect]) {
                QuestionOption::create([
                    'question_bank_id' => $q->id,
                    'option_key' => $key,
                    'option_text' => $text,
                    'is_correct' => $isCorrect,
                ]);
            }
        }
    }

    private function seedFallbackTheories(int $needed): void
    {
        $creatorId = $this->getCreatorUserId();

        $fallbacks = [
            [
                'topic' => 'Academic Research Methods',
                'question_text' => 'Explain the key distinction between primary and secondary sources in academic research, providing one example of each.',
                'model_answer' => 'A primary source is an immediate, first-hand account of an event or original research created during the time under study (e.g., experimental data, diaries, original surveys, or historical artifacts). A secondary source describes, interprets, analyzes, or synthesizes primary sources (e.g., textbook chapters, literature review articles, or analytical biographies).',
                'marking_scheme' => 'Award 0.5 marks for correct definition of primary source with example, and 0.5 marks for correct definition of secondary source with example.',
                'correct_answer' => 'Primary sources are original first-hand accounts (such as raw experimental data or historical documents), while secondary sources analyze, review, or interpret primary sources (such as textbooks or scholarly reviews).',
            ],
            [
                'topic' => 'Effective Study Strategies',
                'question_text' => 'Define the concept of time management in higher education, and explain two practical techniques students can use to prevent procrastination.',
                'model_answer' => 'Time management is the conscious planning and prioritization of time across academic study, assignments, and personal commitments. Two effective techniques include: (1) The Pomodoro Technique (studying in focused 25-minute intervals followed by 5-minute breaks) and (2) Breaking large assignments into smaller milestones with mini-deadlines to reduce overwhelm.',
                'marking_scheme' => 'Award 0.4 marks for definition and 0.3 marks for each valid practical technique explained.',
                'correct_answer' => 'Time management is the systematic planning of time to accomplish academic goals. Techniques include the Pomodoro Technique (structured intervals) and breaking tasks into smaller steps using an Eisenhower priority matrix.',
            ],
            [
                'topic' => 'Digital Literacy & Technology',
                'question_text' => 'Discuss the importance of digital literacy for undergraduate students preparing for modern professional careers.',
                'model_answer' => 'Digital literacy encompasses the ability to effectively find, evaluate, communicate, and create information using digital technologies. In modern careers, it enables graduates to collaborate seamlessly using cloud platforms, analyze data to make evidence-based decisions, protect sensitive information against cyber threats, and rapidly adapt to emerging technological tools.',
                'marking_scheme' => 'Award full marks for identifying critical workplace applications: digital collaboration, data handling, online communication, and digital safety.',
                'correct_answer' => 'Digital literacy empowers students to navigate modern digital workplaces, conduct credible research, collaborate across remote platforms, and safely manage digital workflows and information.',
            ],
            [
                'topic' => 'Academic Writing & Integrity',
                'question_text' => 'Explain what plagiarism is, and describe two effective citation practices students should follow to avoid it.',
                'model_answer' => 'Plagiarism is presenting another person’s ideas, words, data, or creative works as one’s own without proper acknowledgment. To avoid it, students should: (1) Always cite the original source using appropriate reference formats (such as APA or Harvard) whenever quoting or summarizing, and (2) Paraphrase ideas in their own original voice rather than copying sentence structures.',
                'marking_scheme' => 'Award 0.4 marks for clear definition and 0.3 marks each for two valid citation/writing practices.',
                'correct_answer' => 'Plagiarism is copying or using another person\'s words or ideas without attribution. It can be avoided by accurate citation/referencing of sources and rewriting concepts in one\'s own words while keeping source attribution.',
            ],
            [
                'topic' => 'Critical Thinking & Problem Solving',
                'question_text' => 'What is critical thinking, and why is it considered a foundational competency in university education?',
                'model_answer' => 'Critical thinking is the objective, reasoned analysis and evaluation of an issue or evidence to form a well-founded judgment. It is foundational in university education because it moves students beyond passive memorization to questioning assumptions, synthesizing diverse viewpoints, evaluating source credibility, and solving complex real-world problems.',
                'marking_scheme' => 'Award full marks for explaining objective evaluation of evidence and distinguishing memorization from analytical problem-solving.',
                'correct_answer' => 'Critical thinking is the objective analysis and evaluation of evidence and ideas. It is fundamental because it fosters analytical problem-solving, intellectual independence, and sound decision-making.',
            ],
        ];

        foreach (array_slice($fallbacks, 0, $needed) as $fb) {
            QuestionBank::create([
                'created_by' => $creatorId,
                'lecturer_id' => $creatorId,
                'topic' => $fb['topic'],
                'level' => '100',
                'question_text' => $fb['question_text'],
                'question_type' => 'theory',
                'difficulty' => 'medium',
                'model_answer' => $fb['model_answer'],
                'marking_scheme' => $fb['marking_scheme'],
                'correct_answer' => $fb['correct_answer'],
                'suggested_marks' => 1,
                'is_active' => true,
                'is_free_sample' => true,
            ]);
        }
    }

    private function seedFallbackFillIns(int $needed): void
    {
        $creatorId = $this->getCreatorUserId();

        $fallbacks = [
            [
                'topic' => 'General Computing Skills',
                'question_text' => 'The main component of a computer that carries out instructions of a program is known as the ________ (abbreviation).',
                'correct_answer' => 'CPU',
                'model_answer' => 'CPU',
            ],
            [
                'topic' => 'Intellectual Property',
                'question_text' => 'The exclusive legal right granted to an author or creator to print, publish, or record artistic or literary work is called a ________.',
                'correct_answer' => 'copyright',
                'model_answer' => 'copyright',
            ],
            [
                'topic' => 'Scientific Methodology',
                'question_text' => 'In scientific inquiry, a tentative, testable explanation for an observed phenomenon is called a ________.',
                'correct_answer' => 'hypothesis',
                'model_answer' => 'hypothesis',
            ],
            [
                'topic' => 'Information Networks',
                'question_text' => 'The global system of interconnected computer networks that communicate using TCP/IP is commonly known as the ________.',
                'correct_answer' => 'Internet',
                'model_answer' => 'Internet',
            ],
            [
                'topic' => 'Academic Referencing',
                'question_text' => 'The practice of formally acknowledging the author and source of borrowed ideas in an academic paper is called ________.',
                'correct_answer' => 'referencing',
                'model_answer' => 'referencing',
            ],
        ];

        foreach (array_slice($fallbacks, 0, $needed) as $fb) {
            QuestionBank::create([
                'created_by' => $creatorId,
                'lecturer_id' => $creatorId,
                'topic' => $fb['topic'],
                'level' => '100',
                'question_text' => $fb['question_text'],
                'question_type' => 'fill_in',
                'difficulty' => 'easy',
                'correct_answer' => $fb['correct_answer'],
                'model_answer' => $fb['model_answer'],
                'suggested_marks' => 1,
                'is_active' => true,
                'is_free_sample' => true,
            ]);
        }
    }
}
