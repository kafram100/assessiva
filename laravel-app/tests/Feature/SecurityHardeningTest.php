<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\User;
use App\Models\UserPracticeSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    private function createStudent(): User
    {
        return User::create([
            'name' => 'Student',
            'username' => 'student' . uniqid(),
            'email' => 'student' . uniqid() . '@example.com',
            'password' => bcrypt('password'),
            'role' => UserRole::User,
            'status' => UserStatus::Approved,
            'is_active' => true,
            'free_questions_remaining' => 20,
            'tokens' => 0,
        ]);
    }

    public function test_web_responses_include_security_headers(): void
    {
        $response = $this->get('/');

        $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
    }

    public function test_student_cannot_access_another_students_practice_session(): void
    {
        $owner = $this->createStudent();
        $attacker = $this->createStudent();

        $session = UserPracticeSession::create([
            'user_id' => $owner->id,
            'topic' => 'Security Test',
            'questions' => [1],
        ]);

        $this->actingAs($attacker)->get(route('student.practice.take', $session->id))->assertStatus(403);
        $this->actingAs($attacker)->post(route('student.practice.submit', $session->id), ['responses' => []])->assertStatus(403);
        $this->actingAs($attacker)->get(route('student.practice.result', $session->id))->assertStatus(403);
    }

    public function test_student_is_blocked_from_admin_question_bank_and_bulk_delete(): void
    {
        $student = $this->createStudent();

        $this->actingAs($student)->get(route('admin.question-bank-catalog.index'))->assertStatus(403);
        $this->actingAs($student)->post(route('admin.question-bank-catalog.bulk-delete'), ['ids' => [1]])->assertStatus(403);
        $this->actingAs($student)->get(route('admin.billing-settings'))->assertStatus(403);
    }

    public function test_paystack_webhook_rejects_invalid_signature(): void
    {
        config()->set('services.paystack.secret_key', 'sk_live_test_secret');

        $this->postJson(route('webhook.paystack'), ['event' => 'charge.success'], [
            'x-paystack-signature' => 'invalid-signature',
        ])->assertStatus(400);
    }
}
