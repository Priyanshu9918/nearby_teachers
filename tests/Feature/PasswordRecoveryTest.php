<?php

namespace Tests\Feature;

use App\Jobs\RevokeChatSessions;
use App\Jobs\SendEmailCode;
use App\Jobs\SendPasswordResetLink;
use App\Services\AuthenticationService;
use Firebase\JWT\JWT;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\Support\NumericTestIds;
use Tests\TestCase;

class PasswordRecoveryTest extends TestCase
{
    private int $userId;

    private string $email = 'anita@example.com';

    private bool $transactionStarted = false;

    protected function setUp(): void
    {
        parent::setUp();
        $database = getenv('ONBOARDING_TEST_DATABASE');
        if (! $database) {
            $this->markTestSkipped('Set ONBOARDING_TEST_DATABASE to a disposable MySQL database ending in _test.');
        }
        $this->assertStringEndsWith('_test', $database);
        config([
            'database.connections.mysql.url' => null, 'database.connections.mysql.database' => $database,
            'services.nearby_teacher.jwt_secret' => str_repeat('test-secret-', 6),
            'mail.default' => 'array',
        ]);
        DB::purge('mysql');
        Artisan::call('migrate', ['--force' => true]);
        DB::beginTransaction();
        $this->transactionStarted = true;
        $this->userId = NumericTestIds::next();
        DB::table('users')->insert([
            'id' => $this->userId, 'account_type' => 'learner', 'full_name' => 'Anita',
            'email' => $this->email, 'phone' => '+919876543210', 'phone_verified_at' => now(),
            'profile_completed_at' => now(), 'date_of_birth' => '2000-01-01', 'password_hash' => Hash::make('old-password'),
        ]);
        Queue::fake();
    }

    protected function tearDown(): void
    {
        if ($this->transactionStarted) {
            DB::rollBack();
        }
        parent::tearDown();
    }

    public function test_login_accepts_email_only_and_normalizes_case(): void
    {
        $this->postJson('/auth/login', ['phone' => '+919876543210', 'password' => 'old-password'])
            ->assertUnprocessable()->assertJsonValidationErrors(['email', 'phone']);
        $this->postJson('/auth/login', ['email' => 'ANITA@example.com', 'password' => 'old-password'])
            ->assertOk()->assertJsonStructure(['token'])->assertJsonMissingPath('user.password_hash');
        $this->postJson('/auth/login', ['email' => $this->email, 'password' => 'wrong-password'])->assertUnauthorized();
    }

    public function test_incomplete_profile_cannot_password_login_or_receive_a_login_token(): void
    {
        DB::table('users')->where('id', $this->userId)->update(['profile_completed_at' => null]);
        $this->postJson('/auth/login', ['email' => $this->email, 'password' => 'old-password'])
            ->assertStatus(409)->assertJsonPath('code', 'REGISTRATION_INCOMPLETE')
            ->assertJsonPath('registrationRequired', true)->assertJsonPath('registrationCompleted', false)
            ->assertJsonPath('nextScreen', 'onboarding')->assertJsonPath('nextStepEndpoint', '/auth/register')
            ->assertJsonMissingPath('token')->assertJsonMissingPath('user');
        $this->assertSame(1, DB::table('auth_activity')->where('event', 'email_login')
            ->where('successful', false)->where('status_code', 409)->count());
        $this->postJson('/auth/login', ['email' => $this->email, 'password' => 'wrong-password'])
            ->assertUnauthorized()->assertJsonMissingPath('code');
        $this->assertNull(DB::table('users')->where('id', $this->userId)->value('profile_completed_at'));
    }

    public function test_incomplete_account_with_saved_password_can_resume_via_otp_and_restore_saved_details(): void
    {
        DB::table('users')->where('id', $this->userId)->update(['profile_completed_at' => null]);
        DB::table('otp_codes')->insert([
            'id' => NumericTestIds::next(), 'phone' => '+919876543210',
            'code_hash' => Hash::make('123456'), 'expires_at' => now()->addMinutes(10),
        ]);
        $verified = $this->postJson('/auth/otp/verify', [
            'authMethod' => 'phone_otp', 'phone' => '+919876543210', 'code' => '123456',
        ])->assertOk()->assertJsonPath('user.id', $this->userId)->assertJsonPath('nextScreen', 'onboarding');
        $bearer = ['Authorization' => 'Bearer '.$verified->json('token')];
        $this->getJson('/auth/onboarding', $bearer)->assertOk()
            ->assertJsonPath('draft.fullName', 'Anita')->assertJsonPath('draft.email', $this->email)
            ->assertJsonPath('draft.phone', '+919876543210')->assertJsonPath('draft.passwordSet', true)
            ->assertJsonPath('autosaveEnabled', false)->assertJsonMissingPath('draft.password')
            ->assertJsonMissingPath('user.password_hash');
        $this->patchJson('/auth/onboarding', ['fullName' => 'Unsaved change'], $bearer)->assertStatus(409);
        $this->assertSame('Anita', DB::table('users')->where('id', $this->userId)->value('full_name'));
        $this->postJson('/auth/register', [
            'accountType' => 'student', 'fullName' => 'Anita', 'email' => $this->email,
            'password' => 'old-password', 'termsAccepted' => true,
            'acknowledgeTeachersNotBackgroundChecked' => true,
        ], $bearer)->assertOk()->assertJsonPath('registrationCompleted', true);
        $this->postJson('/auth/login', ['email' => $this->email, 'password' => 'old-password'])->assertOk();
        $this->assertSame(1, DB::table('users')->count());
    }

    public function test_forgot_response_is_generic_and_link_is_hashed(): void
    {
        $known = $this->postJson('/auth/forgot-password', ['email' => $this->email])
            ->assertOk()->assertJsonMissingPath('token')->assertJsonMissingPath('resetUrl')->json();
        $unknown = $this->postJson('/auth/forgot-password', ['email' => 'unknown@example.com'])->assertOk()->json();
        $this->assertSame($known, $unknown);
        DB::table('users')->where('id', $this->userId)->update(['suspended_at' => now()]);
        $this->assertSame($known, $this->postJson('/auth/forgot-password', ['email' => $this->email])->assertOk()->json());
        Queue::assertPushed(SendPasswordResetLink::class, 1);
        $job = Queue::pushed(SendPasswordResetLink::class)->last();
        $this->assertInstanceOf(ShouldBeEncrypted::class, $job);
        $row = DB::table('password_reset_links')->where('id', $job->linkId)->first();
        $this->assertSame(hash('sha256', $job->token), $row->token_hash);
    }

    public function test_local_mail_fallback_returns_test_link(): void
    {
        config(['mail.default' => 'log']);
        $url = $this->postJson('/auth/forgot-password', ['email' => $this->email])->assertOk()
            ->assertJsonPath('testMode', true)->json('resetUrl');
        $this->assertStringContainsString('/reset-password/', $url);
        Queue::assertNotPushed(SendPasswordResetLink::class);
        $this->get($url)->assertOk()->assertSee('New password');
        $this->postJson('/auth/reset-password', $this->resetBody(basename($url)))->assertOk();
    }

    public function test_email_verification_uses_same_local_fallback(): void
    {
        config(['mail.default' => 'null']);
        $token = app(AuthenticationService::class)->issueSessionToken($this->userId);
        $this->withHeader('Authorization', 'Bearer '.$token);
        $otp = $this->postJson('/auth/email/verification/request')->assertOk()->assertJsonPath('testMode', true)->json('otp');
        Queue::assertNotPushed(SendEmailCode::class);
        $this->postJson('/auth/email/verification/verify', ['code' => $otp])->assertOk()->assertJsonPath('emailVerified', true);
    }

    public function test_registered_account_cannot_use_mobile_otp_as_login(): void
    {
        DB::table('otp_codes')->insert([
            'id' => NumericTestIds::next(), 'phone' => '+919876543210',
            'code_hash' => Hash::make('123456'), 'expires_at' => now()->addMinutes(10), 'created_at' => now(),
        ]);
        $this->postJson('/auth/otp/verify', ['phone' => '+919876543210', 'code' => '123456'])
            ->assertStatus(409)->assertJsonPath('loginRequired', true)->assertJsonMissingPath('token');
    }

    public function test_reset_changes_hash_revokes_tokens_and_records_history(): void
    {
        $auth = app(AuthenticationService::class);
        $oldSession = $auth->issueSessionToken($this->userId);
        $oldOtp = $auth->issueOtpToken($this->userId);
        $legacy = JWT::encode(['sub' => (string) $this->userId, 'iss' => 'nearby-teacher-otp'], config('services.nearby_teacher.jwt_secret'), 'HS256');
        $token = $this->requestLink();
        $this->postJson('/auth/reset-password', $this->resetBody($token))->assertOk();
        $saved = DB::table('users')->where('id', $this->userId)->first();
        $this->assertTrue(Hash::check('new-password', $saved->password_hash));
        $this->assertSame(1, $saved->auth_version);
        $this->assertNotNull($saved->email_verified_at);
        foreach ([$oldSession, $oldOtp, $legacy] as $oldToken) {
            $this->assertNull($auth->authenticate($oldToken));
        }
        $this->assertDatabaseHas('business_activity', ['event' => 'auth.password_reset', 'entity_id' => $this->userId]);
        Queue::assertPushed(RevokeChatSessions::class, fn ($job) => $job->authVersion === 1 && $job->userId === $this->userId);
        $this->postJson('/auth/login', ['email' => $this->email, 'password' => 'old-password'])->assertUnauthorized();
        $this->postJson('/auth/login', ['email' => $this->email, 'password' => 'new-password'])->assertOk();
        $this->postJson('/auth/reset-password', $this->resetBody($token))->assertUnprocessable();
    }

    public function test_expired_and_replaced_links_cannot_reset_password(): void
    {
        $old = $this->requestLink();
        $oldJob = Queue::pushed(SendPasswordResetLink::class)->last();
        $new = $this->requestLink();
        $this->assertNotNull(DB::table('password_reset_links')->where('id', $oldJob->linkId)->value('consumed_at'));
        Mail::shouldReceive('raw')->never();
        $oldJob->handle();
        $this->postJson('/auth/reset-password', $this->resetBody($old))->assertUnprocessable();
        DB::table('password_reset_links')->whereNull('consumed_at')->update(['expires_at' => now()->subSecond()]);
        $this->get(route('password-reset.show', ['token' => $new]))->assertSee('expired');
        $this->postJson('/auth/reset-password', $this->resetBody($new))->assertUnprocessable();
        $this->assertTrue(Hash::check('old-password', DB::table('users')->where('id', $this->userId)->value('password_hash')));
    }

    public function test_web_form_uses_same_password_rules_and_is_single_use(): void
    {
        $token = $this->requestLink();
        $url = route('password-reset.show', ['token' => $token]);
        $this->get($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->post($url, ['password' => 'short', 'password_confirmation' => 'short'])->assertSessionHasErrors('password');
        $this->post($url, ['password' => 'new-password', 'password_confirmation' => 'different'])->assertSessionHasErrors('password');
        $this->post($url, ['password' => 'new-password', 'password_confirmation' => 'new-password'])->assertOk()->assertSee('has been reset');
        $this->get($url)->assertSee('already been used');
    }

    public function test_email_verification_has_separate_purpose_and_email_changes_clear_verification(): void
    {
        $token = app(AuthenticationService::class)->issueSessionToken($this->userId);
        $this->withHeader('Authorization', 'Bearer '.$token);
        $this->postJson('/auth/email/verification/request')->assertOk();
        $job = Queue::pushed(SendEmailCode::class)->last();
        $this->postJson('/auth/reset-password', $this->resetBody(str_repeat('a', 64)))->assertUnprocessable();
        $this->postJson('/auth/email/verification/verify', ['code' => $job->code])->assertOk()->assertJsonPath('emailVerified', true);
        $this->patchJson('/auth/onboarding', ['email' => 'new-address@example.com'])->assertOk();
        $this->assertDatabaseHas('users', ['id' => $this->userId, 'email_verified_at' => null]);
    }

    public function test_email_job_sends_link_through_configured_transport(): void
    {
        $token = $this->requestLink();
        Mail::shouldReceive('raw')->once()->withArgs(fn ($text, $callback) => str_contains($text, '/reset-password/'.$token) && is_callable($callback));
        Queue::pushed(SendPasswordResetLink::class)->last()->handle();
    }

    private function requestLink(): string
    {
        $this->postJson('/auth/forgot-password', ['email' => $this->email])->assertOk();
        return Queue::pushed(SendPasswordResetLink::class)->last()->token;
    }

    private function resetBody(string $token): array
    {
        return ['token' => $token, 'password' => 'new-password', 'password_confirmation' => 'new-password'];
    }
}
