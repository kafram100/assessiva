<?php

namespace App\Console\Commands;

use App\Models\QuestionBank;
use App\Services\FreeSamplePoolService;
use Illuminate\Console\Command;

class SeedFreeSamplePool extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'assessiva:seed-free-sample-pool {--refresh : Reset and re-select the fixed 20 sample questions pool}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Seed or ensure the fixed 20 questions pool (10 MCQs, 5 Theory, 5 Fill-in) for free tokens';

    /**
     * Execute the console command.
     */
    public function handle(FreeSamplePoolService $poolService): int
    {
        $this->info('Initializing Assessiva Free Sample Questions Pool...');

        $refresh = (bool) $this->option('refresh');
        $poolService->ensurePoolExists($refresh);

        $mcqCount = QuestionBank::where('is_active', true)->where('is_free_sample', true)->where('question_type', 'mcq')->count();
        $theoryCount = QuestionBank::where('is_active', true)->where('is_free_sample', true)->whereIn('question_type', ['theory', 'short_answer'])->count();
        $fillInCount = QuestionBank::where('is_active', true)->where('is_free_sample', true)->where('question_type', 'fill_in')->count();
        $total = $mcqCount + $theoryCount + $fillInCount;

        $this->table(
            ['Question Type', 'Target', 'Active in Free Pool'],
            [
                ['Multiple Choice (MCQ)', 10, $mcqCount],
                ['Theory / Short Answer', 5, $theoryCount],
                ['Fill-in-the-blank', 5, $fillInCount],
                ['TOTAL FIXED POOL', 20, $total],
            ]
        );

        $this->info('Free sample pool is active and ready.');

        return Command::SUCCESS;
    }
}
