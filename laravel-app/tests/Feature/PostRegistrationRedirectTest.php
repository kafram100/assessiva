<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\EmailOtp;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class PostRegistrationRedirectTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_is_redirected_to_practice_hub_after_successful_registration_and_otp_verification(): void
    {
        Mail::fake();

        // 1. Submit registration form
        $response = $this->post(route('register'), [
            'name' => 'Alice Student',
            'email' => 'alice@example.com',
            'phone' => '0241234567',
            'educational_level' => 'Tertiary',
            'password' => 'Password123#',
            'password_confirmation' => 'Password123#',
        ]);

        $response->assertRedirect(route('otp.verify'));

        $user = User::where('email', 'alice@example.com')->first();
        $this->assertNotNull($user);

        // Retrieve valid OTP record
        $otpRecord = EmailOtp::where('user_id', $user->id)->first();
        $this->assertNotNull($otpRecord);

        // We know the plain OTP matches what was generated, or we can set a known hash
        $knownOtp = '123456';
        $otpRecord->update(['otp_hash' => hash('sha256', $knownOtp)]);

        // 2. Submit the OTP
        $verifyResponse = $this->withSession(['otp_pending_user_id' => $user->id])
            ->post(route('otp.verify.store'), [
                'otp' => $knownOtp,
            ]);

        // MUST redirect straight into Practice Hub account, NOT landing page
        $verifyResponse->assertRedirect(route('practice-quizzes.index'));
        $this->assertAuthenticatedAs($user);
    }

    public function test_admin_is_redirected_to_admin_dashboard_after_otp_verification(): void
    {
        $admin = User::create([
            'name' => 'Admin User',
            'username' => 'admin' . uniqid(),
            'email' => 'admin' . uniqid() . '@example.com',
            'password' => bcrypt('password'),
            'role' => UserRole::SuperAdmin,
            'status' => UserStatus::Approved,
            'is_active' => true,
        ]);

        $knownOtp = '654321';
        EmailOtp::create([
            'user_id' => $admin->id,
            'otp_hash' => hash('sha256', $knownOtp),
            'expires_at' => now()->addMinutes(5),
            'attempts' => 0,
        ]);

        $response = $this->withSession(['otp_pending_user_id' => $admin->id])
            ->post(route('otp.verify.store'), [
                'otp' => $knownOtp,
            ]);

        $response->assertRedirect(route('admin.dashboard'));
        $this->assertAuthenticatedAs($admin);
    }

    public function test_authenticated_student_visiting_login_or_register_is_redirected_to_practice_hub(): void
    {
        $student = User::create([
            'name' => 'Bob Student',
            'username' => 'bob' . uniqid(),
            'email' => 'bob' . uniqid() . '@example.com',
            'password' => bcrypt('password'),
            'role' => UserRole::User,
            'status' => UserStatus::Approved,
            'is_active' => true,
            'free_questions_remaining' => 20,
            'tokens' => 0,
        ]);

        $responseLogin = $this->actingAs($student)->get(route('login'));
        $responseLogin->assertRedirect(route('practice-quizzes.index'));

        $responseRegister = $this->actingAs($student)->get(route('register'));
        $responseRegister->assertRedirect(route('practice-quizzes.index'));
    }
}
