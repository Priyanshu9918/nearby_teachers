<?php

namespace Tests\Feature;

use App\Services\AuthenticationService;
use App\Services\Presence\UserPresence;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\NumericTestIds;
use Tests\TestCase;

class TokenPresenceStatusTest extends TestCase
{
    private bool $transactionStarted = false;

    private int $teacherId;

    protected function setUp(): void
    {
        parent::setUp();
        $database = getenv('ONBOARDING_TEST_DATABASE');
        if (! $database) {
            $this->markTestSkipped('Set ONBOARDING_TEST_DATABASE to a disposable MySQL database ending in _test.');
        }
        $this->assertStringEndsWith('_test', $database);
        config(['database.connections.mysql.url' => null, 'database.connections.mysql.database' => $database,
            'services.nearby_teacher.jwt_secret' => str_repeat('token-presence-test-secret-', 2)]);
        DB::purge('mysql');
        Artisan::call('migrate', ['--force' => true]);
        DB::beginTransaction();
        $this->transactionStarted = true;

        $this->teacherId = NumericTestIds::next();
        DB::table('users')->insert(['id' => $this->teacherId, 'account_type' => 'teacher',
            'full_name' => 'Presence status teacher', 'phone_verified_at' => now(), 'profile_completed_at' => now()]);

        app(AuthenticationService::class)->issueSessionToken($this->teacherId);
    }

    protected function tearDown(): void
    {
        if ($this->transactionStarted) {
            DB::rollBack();
        }
        parent::tearDown();
    }

    public function test_public_app_can_check_a_provider_by_user_id_without_bearer_authentication(): void
    {
        $this->getJson('/presence/'.$this->teacherId)
            ->assertOk()->assertExactJson([
                'userId' => $this->teacherId,
                'isOnline' => true,
                'status' => 'online',
            ])->assertHeader('Cache-Control', 'no-store');
    }

    public function test_search_is_active_uses_valid_token_even_if_cached_flag_is_stale(): void
    {
        DB::table('users')->where('id', $this->teacherId)->update(['is_online' => false]);

        $row = app(UserPresence::class)->decorate([(object) ['user_id' => $this->teacherId]])[0];
        $this->assertSame(true, $row->isActive);
        $this->getJson('/presence/'.$this->teacherId)->assertOk()->assertJsonPath('isOnline', true);

        DB::table('users')->where('id', $this->teacherId)->increment('auth_version');
        $row = app(UserPresence::class)->decorate([(object) ['user_id' => $this->teacherId]])[0];
        $this->assertSame(false, $row->isActive);
    }

    public function test_expired_tokens_show_offline_before_the_scheduler_removes_them(): void
    {
        DB::table('user_auth_sessions')->where('user_id', $this->teacherId)
            ->update(['expires_at' => now()->timestamp - 1]);

        $this->getJson('/presence/'.$this->teacherId)
            ->assertOk()->assertJsonPath('isOnline', false)->assertJsonPath('status', 'offline');

        $this->artisan('auth-sessions:prune')->assertSuccessful();
        $this->assertDatabaseMissing('user_auth_sessions', ['user_id' => $this->teacherId]);
    }

    public function test_auth_version_invalidation_immediately_marks_all_old_tokens_offline(): void
    {
        DB::table('users')->where('id', $this->teacherId)->increment('auth_version');

        $this->getJson('/presence/'.$this->teacherId)
            ->assertOk()->assertJsonPath('isOnline', false)->assertJsonPath('status', 'offline');
    }

    public function test_learner_status_is_not_disclosed_without_authentication(): void
    {
        $otherLearner = NumericTestIds::next();
        DB::table('users')->insert(['id' => $otherLearner, 'account_type' => 'learner',
            'full_name' => 'Unrelated learner', 'phone_verified_at' => now(), 'profile_completed_at' => now()]);
        app(AuthenticationService::class)->issueSessionToken($otherLearner);

        $this->getJson('/presence/'.$otherLearner)->assertNotFound();
        $this->getJson('/presence/'.(NumericTestIds::next() + 10))->assertNotFound();
    }
}
