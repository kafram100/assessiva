<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Course;
use App\Models\CourseTopic;
use App\Models\QuestionBank;
use App\Models\QuestionOption;
use App\Models\User;
use App\Services\DocumentTextExtractorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use ZipArchive;

class CourseTopicsAndAdminBulkTest extends TestCase
{
    use RefreshDatabase;

    private function createAdmin(): User
    {
        return User::create([
            'name' => 'Super Admin',
            'username' => 'superadmin' . uniqid(),
            'email' => 'admin' . uniqid() . '@example.com',
            'password' => bcrypt('password'),
            'role' => UserRole::SuperAdmin,
            'status' => UserStatus::Approved,
            'is_active' => true,
            'permissions' => ['manage_questions'],
        ]);
    }

    private function createStudent(int $free = 20, int $tokens = 0): User
    {
        return User::create([
            'name' => 'Student',
            'username' => 'student' . uniqid(),
            'email' => 'student' . uniqid() . '@example.com',
            'password' => bcrypt('password'),
            'role' => UserRole::User,
            'status' => UserStatus::Approved,
            'is_active' => true,
            'free_questions_remaining' => $free,
            'tokens' => $tokens,
        ]);
    }

    public function test_admin_can_bulk_delete_selected_questions(): void
    {
        $admin = $this->createAdmin();
        $course = Course::create(['user_id' => $admin->id, 'code' => 'CSC101', 'name' => 'Intro to CS']);

        $ids = [];
        for ($i = 1; $i <= 4; $i++) {
            $q = QuestionBank::create([
                'course_id' => $course->id,
                'lecturer_id' => $admin->id,
                'created_by' => $admin->id,
                'topic' => 'Algorithms',
                'question_text' => "Bulk delete test question {$i}",
                'question_type' => 'mcq',
                'difficulty' => 'easy',
                'correct_answer' => 'A',
                'is_active' => true,
            ]);
            $ids[] = $q->id;
        }

        $res = $this->actingAs($admin)->post(route('admin.question-bank-catalog.bulk-delete'), [
            'ids' => [$ids[0], $ids[1], $ids[2]],
        ]);

        $res->assertRedirect();
        $this->assertDatabaseMissing('question_bank', ['id' => $ids[0]]);
        $this->assertDatabaseMissing('question_bank', ['id' => $ids[1]]);
        $this->assertDatabaseMissing('question_bank', ['id' => $ids[2]]);
        $this->assertDatabaseHas('question_bank', ['id' => $ids[3]]);
    }

    public function test_import_commit_requires_valid_topic_and_links_course_topic(): void
    {
        $admin = $this->createAdmin();
        $course = Course::create(['user_id' => $admin->id, 'code' => 'BIO101', 'name' => 'Cell Biology']);

        // Rejects empty/General topic
        $badRes = $this->actingAs($admin)->postJson(route('admin.question-bank-catalog.import.commit'), [
            'course_id' => $course->id,
            'level' => 'Level 100',
            'questions' => [
                [
                    'question_type' => 'mcq',
                    'question_text' => 'What is the powerhouse of the cell?',
                    'options' => [
                        ['key' => 'A', 'text' => 'Mitochondria', 'is_correct' => true],
                        ['key' => 'B', 'text' => 'Nucleus', 'is_correct' => false],
                    ],
                    'correct_answer' => 'A',
                    'topic' => 'General',
                    'skip' => false,
                ],
            ],
        ]);
        $badRes->assertStatus(422);

        // Accepts real topic and creates CourseTopic + QuestionBank
        $okRes = $this->actingAs($admin)->postJson(route('admin.question-bank-catalog.import.commit'), [
            'course_id' => $course->id,
            'level' => 'Level 100',
            'topics' => ['Cell Organelles'],
            'questions' => [
                [
                    'question_type' => 'mcq',
                    'question_text' => 'What is the powerhouse of the cell?',
                    'options' => [
                        ['key' => 'A', 'text' => 'Mitochondria', 'is_correct' => true],
                        ['key' => 'B', 'text' => 'Nucleus', 'is_correct' => false],
                    ],
                    'correct_answer' => 'A',
                    'topic' => 'Cell Organelles',
                    'skip' => false,
                ],
            ],
        ]);

        $okRes->assertStatus(200);
        $this->assertDatabaseHas('course_topics', ['course_id' => $course->id, 'name' => 'Cell Organelles']);
        $topic = CourseTopic::where('course_id', $course->id)->where('name', 'Cell Organelles')->first();
        $this->assertDatabaseHas('question_bank', [
            'course_id' => $course->id,
            'topic_id' => $topic->id,
            'topic' => 'Cell Organelles',
        ]);
    }

    public function test_student_course_topics_endpoint_and_strict_topic_generation(): void
    {
        $admin = $this->createAdmin();
        $course = Course::create(['user_id' => $admin->id, 'code' => 'NET201', 'name' => 'Computer Networks']);
        $t1 = CourseTopic::create(['course_id' => $course->id, 'name' => 'OSI Model', 'sort_order' => 0]);
        $t2 = CourseTopic::create(['course_id' => $course->id, 'name' => 'TCP/IP Routing', 'sort_order' => 1]);
        CourseTopic::create(['course_id' => $course->id, 'name' => 'Empty Topic With No Questions', 'sort_order' => 2]);

        for ($i = 1; $i <= 4; $i++) {
            $q = QuestionBank::create([
                'course_id' => $course->id,
                'topic_id' => $t1->id,
                'topic' => 'OSI Model',
                'lecturer_id' => $admin->id,
                'created_by' => $admin->id,
                'question_text' => "OSI Question {$i}",
                'question_type' => 'mcq',
                'difficulty' => 'easy',
                'correct_answer' => 'A',
                'is_active' => true,
            ]);
            QuestionOption::create(['question_bank_id' => $q->id, 'option_key' => 'A', 'option_text' => 'Layer', 'is_correct' => true]);
            QuestionOption::create(['question_bank_id' => $q->id, 'option_key' => 'B', 'option_text' => 'Other', 'is_correct' => false]);
        }

        for ($i = 1; $i <= 4; $i++) {
            $q = QuestionBank::create([
                'course_id' => $course->id,
                'topic_id' => $t2->id,
                'topic' => 'TCP/IP Routing',
                'lecturer_id' => $admin->id,
                'created_by' => $admin->id,
                'question_text' => "Routing Question {$i}",
                'question_type' => 'mcq',
                'difficulty' => 'easy',
                'correct_answer' => 'A',
                'is_active' => true,
            ]);
            QuestionOption::create(['question_bank_id' => $q->id, 'option_key' => 'A', 'option_text' => 'Packet', 'is_correct' => true]);
            QuestionOption::create(['question_bank_id' => $q->id, 'option_key' => 'B', 'option_text' => 'Frame', 'is_correct' => false]);
        }

        $student = $this->createStudent(free: 0, tokens: 20);

        // 1. Topics endpoint returns only topics with active questions, ordered, with NO counts
        $topicsRes = $this->actingAs($student)->getJson(route('student.practice.course-topics', $course->id));
        $topicsRes->assertStatus(200);
        $this->assertEquals(['OSI Model', 'TCP/IP Routing'], $topicsRes->json('topics'));

        // 2. Generating for OSI Model returns ONLY OSI Model questions
        $genRes = $this->actingAs($student)->postJson(route('student.practice.generate'), [
            'course_id' => $course->id,
            'topic' => 'OSI Model',
            'question_type' => 'mcqs',
            'count' => 4,
        ]);
        $genRes->assertStatus(200);
        $questions = $genRes->json('questions');
        $this->assertCount(4, $questions);
        foreach ($questions as $q) {
            $this->assertStringContainsString('OSI Question', $q['question_text']);
            $this->assertStringNotContainsString('Routing Question', $q['question_text']);
        }
    }

    public function test_document_extractor_reads_docx_xml_cleanly(): void
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'test_docx_') . '.docx';
        $zip = new ZipArchive();
        $zip->open($tmpFile, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString(
            'word/document.xml',
            '<?xml version="1.0" encoding="UTF-8"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>1. What is HTTP?</w:t></w:r></w:p><w:p><w:r><w:t>A. HyperText Transfer Protocol</w:t></w:r></w:p></w:body></w:document>'
        );
        $zip->close();

        $extractor = app(DocumentTextExtractorService::class);
        $text = $extractor->extractTextFromPath($tmpFile, 'docx');
        @unlink($tmpFile);

        $this->assertStringContainsString('1. What is HTTP?', $text);
        $this->assertStringContainsString('A. HyperText Transfer Protocol', $text);
    }
}
