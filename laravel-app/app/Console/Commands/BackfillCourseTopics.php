<?php

namespace App\Console\Commands;

use App\Models\Course;
use App\Models\CourseTopic;
use App\Models\QuestionBank;
use Illuminate\Console\Command;

class BackfillCourseTopics extends Command
{
    protected $signature = 'assessiva:backfill-course-topics';

    protected $description = 'Sync existing question_bank topic strings into course_topics and link topic_id';

    public function handle(): int
    {
        $courses = Course::all();
        $linked = 0;

        foreach ($courses as $course) {
            $questions = QuestionBank::where('course_id', $course->id)
                ->whereNotNull('topic')
                ->whereRaw("TRIM(topic) <> ''")
                ->get();

            $topicMap = $course->topics()->get()->keyBy(fn ($t) => mb_strtolower($t->name));
            $nextOrder = ($course->topics()->max('sort_order') ?? -1) + 1;

            foreach ($questions as $q) {
                $clean = preg_replace('/\s+/', ' ', trim((string) $q->topic)) ?? '';
                if ($clean === '' || in_array(mb_strtolower($clean), ['general', 'uncategorized', 'uncategorised'], true)) {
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
                if ($q->topic_id !== $topicMap[$lower]->id || $q->topic !== $topicMap[$lower]->name) {
                    $q->update([
                        'topic_id' => $topicMap[$lower]->id,
                        'topic' => $topicMap[$lower]->name,
                    ]);
                    $linked++;
                }
            }
        }

        $this->info("Backfilled and linked {$linked} question(s) to course_topics.");

        return Command::SUCCESS;
    }
}
