<?php

namespace Tests\Feature;

use App\Jobs\NotifyNearbyTeacher;
use App\Jobs\QueueChatMessagePush;
use App\Jobs\SendPushCampaign;
use App\Services\NearbyTeacherEmails;
use App\Services\NotificationContext;
use App\Services\PushAudience;
use App\Services\TemplatePush;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TemplateNotificationsTest extends TestCase
{
    private bool $transaction = false;
    private int $student;
    private int $teacher;
    private int $subject;

    protected function setUp(): void
    {
        parent::setUp();
        $database = getenv('NOTIFICATIONS_TEST_DATABASE');
        if (! $database) { $this->markTestSkipped('Set NOTIFICATIONS_TEST_DATABASE to a disposable database ending in _test.'); }
        $this->assertStringEndsWith('_test', $database);
        config(['app.url' => 'http://localhost', 'database.connections.mysql.url' => null, 'database.connections.mysql.database' => $database,
            'services.nearby_teacher.firebase_messaging_enabled' => true]);
        if (getenv('NOTIFICATIONS_TEST_SOCKET')) {
            config(['database.connections.mysql.unix_socket' => getenv('NOTIFICATIONS_TEST_SOCKET'),
                'database.connections.mysql.host' => 'localhost', 'database.connections.mysql.username' => 'root',
                'database.connections.mysql.password' => '']);
        }
        \Illuminate\Support\Facades\URL::forceRootUrl('http://localhost');
        DB::purge('mysql');
        $this->assertStringEndsWith('_test', DB::connection()->getDatabaseName());
        Artisan::call('migrate', ['--force' => true]);
        DB::beginTransaction(); $this->transaction = true;
        Queue::fake();
        $this->student = $this->user('learner'); $this->teacher = $this->user('teacher');
        $domain = DB::table('subject_domains')->insertGetId(['name' => 'Notification subjects']);
        $this->subject = DB::table('subjects')->insertGetId(['domain_id' => $domain, 'name' => 'Maths']);
    }

    protected function tearDown(): void
    {
        if ($this->transaction) { DB::rollBack(); }
        parent::tearDown();
    }

    private function user(string $role): int
    {
        $id = DB::table('users')->insertGetId(['full_name' => 'Test '.$role, 'account_type' => $role,
            'email' => uniqid().'@example.test', 'phone_verified_at' => now(), 'email_verified_at' => now(),
            'profile_completed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('push_devices')->insert(['user_id' => $id, 'platform' => 'android', 'fid_hash' => hash('sha256', (string) $id), 'fid_ciphertext' => 'test']);
        return $id;
    }

    private function conversation(): int
    {
        return DB::table('conversations')->insertGetId(['learner_id' => $this->student, 'provider_id' => $this->teacher,
            'subject_id' => $this->subject, 'enquiry_area' => 'Civil Lines', 'created_at' => now()]);
    }

    public function test_push_is_deduplicated_and_rollback_removes_campaign_and_history(): void
    {
        $push = app(TemplatePush::class);
        $id = $push->send($this->student, 'A02-N', 'Welcome', 'Body', 'search', [], 'welcome:'.$this->student);
        $this->assertNotNull($id);
        $this->assertNull($push->send($this->student, 'A02-N', 'Welcome', 'Body', 'search', [], 'welcome:'.$this->student));
        $this->assertSame(1, DB::table('notification_dispatches')->where('user_id', $this->student)->count());
        DB::beginTransaction();
        $rolled = $push->send($this->student, 'D05-N', 'Search', 'Body', 'search', [], 'rolled:'.$this->student);
        DB::rollBack();
        $this->assertFalse(DB::table('push_campaigns')->where('id', $rolled)->exists());
        $this->assertFalse(DB::table('notification_dispatches')->where('dedupe_key', 'rolled:'.$this->student)->exists());
        Queue::assertNotPushed(SendPushCampaign::class); // Outer source transaction has not committed.
    }

    public function test_enquiry_uses_actual_context_and_first_reply_hides_raw_text(): void
    {
        $c = $this->conversation();
        app(NearbyTeacherEmails::class)->newStudentEnquiry(DB::table('users')->find($this->student), $this->teacher, $c);
        $push = DB::table('push_campaigns')->where('title', 'New enquiry 📩')->first();
        $this->assertStringContainsString('Maths classes near Civil Lines', $push->body);
        $this->assertSame((string) $c, json_decode($push->data, true)['conversation_id']);
        $id = DB::table('messages')->insertGetId(['conversation_id' => $c, 'sender_id' => $this->teacher, 'body' => 'PRIVATE MESSAGE', 'created_at' => now()]);
        (new QueueChatMessagePush($this->student, $this->teacher, $id))->handle(app(PushAudience::class));
        $reply = DB::table('push_campaigns')->orderByDesc('id')->first();
        $this->assertSame('A07-N', json_decode($reply->data, true)['template_id']);
        $this->assertStringContainsString('Maths', $reply->body);
        $this->assertStringNotContainsString('PRIVATE MESSAGE', $reply->body);
        (new QueueChatMessagePush($this->student, $this->teacher, $id))->handle(app(PushAudience::class));
        $this->assertSame(2, DB::table('push_campaigns')->count());
    }

    public function test_low_results_and_nearby_teacher_only_notify_matching_students_once(): void
    {
        app(NotificationContext::class)->search($this->student, $this->subject, 0, 26.85, 80.95, 7);
        DB::table('teacher_profiles')->insert(['user_id' => $this->teacher, 'slug' => 'notify-test',
            'public_page_slug' => 'notify-test', 'lesson_modes' => '[]', 'latitude' => 26.85, 'longitude' => 80.96, 'is_profile_complete' => true]);
        DB::table('profile_subjects')->insert(['profile_type' => 'teacher', 'profile_id' => $this->teacher, 'subject_id' => $this->subject]);
        $job = new NotifyNearbyTeacher($this->teacher);
        $job->handle(app(\App\Services\NearbyNotificationMatches::class), app(TemplatePush::class));
        $job->handle(app(\App\Services\NearbyNotificationMatches::class), app(TemplatePush::class));
        $this->assertSame(1, DB::table('notification_dispatches')->where('template_id', 'A10-N')->count());
        $this->assertSame(1, DB::table('notification_dispatches')->where('template_id', 'C05-N')->count());
    }

    public function test_unanswered_reminder_and_no_search_reminder_are_idempotent(): void
    {
        app(NotificationContext::class)->activity($this->student);
        app(NotificationContext::class)->activity($this->teacher);
        $old = now()->subDays(3);
        DB::table('users')->where('id', $this->student)->update(['created_at' => $old]);
        DB::table('notification_states')->where('user_id', $this->student)->update(['created_at' => $old]);
        $c = $this->conversation();
        DB::table('messages')->insert(['conversation_id' => $c, 'sender_id' => $this->student, 'body' => 'Question', 'created_at' => now()->subHours(25)]);
        Artisan::call('notifications:send-reminders'); Artisan::call('notifications:send-reminders');
        $this->assertSame(1, DB::table('notification_dispatches')->where('template_id', 'D04-N')->count());
        $this->assertSame(1, DB::table('notification_dispatches')->where('template_id', 'D05-N')->count());
    }

    public function test_notification_reports_are_registered_and_preferences_require_authentication(): void
    {
        foreach (['notification-states', 'notification-dispatches'] as $key) {
            $definition = config('reports.'.$key);
            $this->assertNotEmpty($definition['columns']);
            foreach ($definition['columns'] as $column) { $this->assertTrue(Schema::hasColumn($definition['table'], $column)); }
        }
        $this->getJson('/notifications/preferences')->assertUnauthorized();
        $this->patchJson('/notifications/preferences', ['marketingEmail' => true])->assertUnauthorized();
    }
    public function test_reports_filter_and_export_under_admin_session_and_log_access(): void
    {
        app(TemplatePush::class)->send($this->student, 'A02-N', 'Welcome', 'Body', 'search', [], 'report:'.$this->student);
        $this->get('/admin/reports/notification-dispatches')->assertRedirect(route('admin.login'));
        $this->withSession(['admin_authenticated' => true])->get('/admin/reports/notification-dispatches?q=A02-N')->assertOk()->assertSee('A02-N');
        $response = $this->get('/admin/reports/notification-dispatches?q=A02-N&export=1')->assertOk();
        $csv = $response->streamedContent();
        $this->assertStringContainsString('A02-N', $csv);
        $this->assertStringNotContainsString('latitude', $csv);
        $this->assertTrue(DB::table('admin_report_access_log')->where('report', 'notification-dispatches')->exists());
    }

    public function test_unsubscribe_requires_signature_and_campaign_rechecks_opt_in(): void
    {
        \App\Http\Controllers\Api\NotificationPreferencesController::save($this->teacher, true);
        $this->get('/email/unsubscribe/'.$this->teacher)->assertForbidden();
        $url = \Illuminate\Support\Facades\URL::signedRoute('email.unsubscribe', ['user' => $this->teacher]);
        $this->get($url)->assertOk();
        $this->assertEquals(1, DB::table('notification_states')->where('user_id', $this->teacher)->value('marketing_email'));
        $this->post($url)->assertOk();
        $this->assertEquals(0, DB::table('notification_states')->where('user_id', $this->teacher)->value('marketing_email'));
        \Illuminate\Support\Facades\Mail::fake();
        (new \App\Jobs\SendTeacherLaunchEmail($this->teacher, $this->subject))->handle();
        \Illuminate\Support\Facades\Mail::assertNothingSent();
    }

    public function test_blocked_or_suspended_users_get_no_chat_or_nearby_push(): void
    {
        $c = $this->conversation();
        $id = DB::table('messages')->insertGetId(['conversation_id' => $c, 'sender_id' => $this->teacher, 'body' => 'hidden', 'created_at' => now()]);
        DB::table('blocks')->insert(['blocker_id' => $this->student, 'blocked_id' => $this->teacher, 'created_at' => now()]);
        (new QueueChatMessagePush($this->student, $this->teacher, $id))->handle(app(PushAudience::class));
        $this->assertSame(0, DB::table('push_campaigns')->count());
        DB::table('users')->where('id', $this->student)->update(['suspended_at' => now()]);
        $this->assertNull(app(TemplatePush::class)->send($this->student, 'A02-N', 'Welcome', 'Body', 'search', [], 'blocked-test'));
    }

    private function publishedTeacher(): void
    {
        DB::table('teacher_profiles')->insert(['user_id' => $this->teacher, 'lesson_modes' => '["online"]',
            'public_page_slug' => 'notification-teacher', 'is_profile_complete' => true,
            'city' => 'Lucknow', 'district' => 'Lucknow', 'country_code' => 'IN',
            'bio' => 'Experienced teacher teaching maths to students.', 'latitude' => 26.85, 'longitude' => 80.96]);
        DB::table('profile_subjects')->insert(['profile_type' => 'teacher', 'profile_id' => $this->teacher, 'subject_id' => $this->subject]);
        app(\App\Reporting\BusinessActivityRecorder::class)->record('teacher.profile_published', $this->teacher, $this->teacher,
            after: ['status' => 'published', 'terms_accepted' => true, 'profile_complete' => true]);
    }

    public function test_incomplete_profile_share_and_inactivity_reminders_use_real_eligibility(): void
    {
        $this->publishedTeacher();
        app(NotificationContext::class)->activity($this->teacher);
        DB::table('teacher_profiles')->where('user_id', $this->teacher)->update(['bio' => null]);
        DB::table('users')->where('id', $this->teacher)->update(['created_at' => now()->subDays(4), 'referral_points' => 0]);
        DB::table('business_activity')->where('actor_user_id', $this->teacher)->where('event', 'teacher.profile_published')->update(['created_at' => now()->subDays(4)]);
        Artisan::call('notifications:send-reminders');
        $this->assertSame(1, DB::table('notification_dispatches')->where('template_id', 'D01-N')->count());
        $this->assertSame(1, DB::table('notification_dispatches')->where('template_id', 'D02-N')->count());
        $this->assertSame(0, DB::table('notification_dispatches')->where('template_id', 'D03-N')->count());
    }

    public function test_student_search_followup_and_inactivity_counts_match_nearby_published_teachers(): void
    {
        $this->publishedTeacher();
        app(NotificationContext::class)->search($this->student, $this->subject, 8, 26.85, 80.95, 7);
        DB::table('notification_states')->where('user_id', $this->student)->update([
            'last_search_at' => now()->subDays(2), 'last_active_at' => now()->subDays(31)]);
        Artisan::call('notifications:send-reminders'); Artisan::call('notifications:send-reminders');
        $this->assertSame(1, DB::table('notification_dispatches')->where('template_id', 'D06-N')->count());
        $this->assertSame(1, DB::table('notification_dispatches')->where('template_id', 'D07-N')->count());
    }

    public function test_preferences_only_update_authenticated_user(): void
    {
        config(['services.nearby_teacher.jwt_secret' => str_repeat('notification-test-secret', 3)]);
        $this->withToken(app(\App\Services\AuthenticationService::class)->issueOtpToken($this->student));
        $this->patchJson('/notifications/preferences', ['marketingEmail' => true, 'userId' => $this->teacher])
            ->assertOk()->assertJsonPath('marketingEmail', true);
        $this->assertEquals(1, DB::table('notification_states')->where('user_id', $this->student)->value('marketing_email'));
        $this->assertNull(DB::table('notification_states')->where('user_id', $this->teacher)->value('marketing_email'));
    }

    public function test_inactive_provider_uses_recorded_subject_and_city_searches(): void
    {
        $this->publishedTeacher();
        $city = DB::table('cities')->insertGetId(['name' => 'Notification city']);
        DB::table('teacher_profiles')->where('user_id', $this->teacher)->update(['city_id' => $city]);
        app(NotificationContext::class)->activity($this->teacher);
        DB::table('notification_states')->where('user_id', $this->teacher)->update(['last_active_at' => now()->subDays(31)]);
        DB::table('search_analytics')->insert(['search_type' => 'subject', 'location_type' => 'city',
            'subject_id' => $this->subject, 'city_id' => $city, 'result_count' => 1, 'created_at' => now()]);
        Artisan::call('notifications:send-reminders');
        $dispatch = DB::table('notification_dispatches')->where('template_id', 'D03-N')->first();
        $this->assertNotNull($dispatch);
        $this->assertStringContainsString('1 searches for Maths', DB::table('push_campaigns')->find($dispatch->campaign_id)->body);
    }

    public function test_launch_campaign_requires_opt_in_and_is_queued_only_once(): void
    {
        $this->publishedTeacher();
        Artisan::call('notifications:teacher-launch', ['subject' => $this->subject, '--send' => true]);
        $this->assertSame(0, DB::table('notification_dispatches')->where('template_id', 'B02-E')->count());
        \App\Http\Controllers\Api\NotificationPreferencesController::save($this->teacher, true);
        Artisan::call('notifications:teacher-launch', ['subject' => $this->subject, '--send' => true]);
        Artisan::call('notifications:teacher-launch', ['subject' => $this->subject, '--send' => true]);
        $this->assertSame(1, DB::table('notification_dispatches')->where('template_id', 'B02-E')->count());
    }

    public function test_referral_credit_queues_points_push_once_with_source_credit(): void
    {
        config(['services.nearby_teacher.jwt_secret' => str_repeat('notification-test-secret', 3)]);
        DB::table('users')->where('id', $this->teacher)->update(['referral_code' => 'NOTIFYTEST']);
        $before = (int) DB::table('users')->where('id', $this->teacher)->value('referral_points');
        $this->withToken(app(\App\Services\AuthenticationService::class)->issueOtpToken($this->student));
        $this->postJson('/referrals/redeem', ['code' => 'NOTIFYTEST'])->assertOk();
        $this->postJson('/referrals/redeem', ['code' => 'NOTIFYTEST'])->assertStatus(409);
        $this->assertEquals($before + 50, DB::table('users')->where('id', $this->teacher)->value('referral_points'));
        $this->assertSame(1, DB::table('notification_dispatches')->where('template_id', 'A08-N')->count());
    }

}
