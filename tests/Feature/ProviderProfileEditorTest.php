<?php

namespace Tests\Feature;

use App\Reporting\BusinessActivityRecorder;
use App\Services\AuthenticationService;
use App\Services\CustomSubjectApproval;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\NumericTestIds;
use Tests\TestCase;

class ProviderProfileEditorTest extends TestCase
{
    private int $userId;

    private int $subjectId;

    private bool $transactionStarted = false;

    protected function setUp(): void
    {
        parent::setUp();
        $database = getenv('ONBOARDING_TEST_DATABASE');
        if (! $database) {
            $this->markTestSkipped('Set ONBOARDING_TEST_DATABASE to a disposable MySQL database ending in _test.');
        }
        $this->assertStringEndsWith('_test', $database);
        config(['database.default' => 'mysql', 'database.connections.mysql.url' => null, 'database.connections.mysql.database' => $database, 'app.url' => 'http://localhost']);
        $this->app['url']->forceRootUrl('http://localhost');
        DB::purge('mysql');
        Artisan::call('migrate', ['--force' => true]);
        DB::beginTransaction();
        $this->transactionStarted = true;
        $this->userId = NumericTestIds::next();
        DB::table('users')->insert(['id' => $this->userId, 'account_type' => 'institute', 'full_name' => 'Example Academy',
            'phone_verified_at' => now(), 'profile_completed_at' => now()]);
        DB::table('institute_profiles')->insert(['id' => NumericTestIds::next(), 'user_id' => $this->userId, 'lesson_modes' => '[]']);
        $domain = DB::table('subject_domains')->insertGetId(['name' => 'Provider editor tests']);
        $this->subjectId = DB::table('subjects')->insertGetId(['domain_id' => $domain, 'name' => 'Mathematics']);
        $auth = \Mockery::mock(AuthenticationService::class);
        $auth->shouldReceive('authenticate')->with('provider-token')->andReturnUsing(
            fn () => (new AuthenticationService)->publicUser(DB::table('users')->where('id', $this->userId)->first())
        );
        $this->app->instance(AuthenticationService::class, $auth);
        $this->withToken('provider-token');
    }

    protected function tearDown(): void
    {
        if ($this->transactionStarted) {
            DB::rollBack();
        }
        parent::tearDown();
    }

    private function useTeacher(): void
    {
        DB::table('users')->where('id', $this->userId)->update(['account_type' => 'teacher']);
        DB::table('teacher_profiles')->insert(['id' => NumericTestIds::next(), 'user_id' => $this->userId, 'lesson_modes' => '[]']);
    }

    public static function providers(): array
    {
        return [['teacher'], ['institute']];
    }

    #[DataProvider('providers')]
    public function test_public_profile_returns_saved_links_or_null(string $type): void
    {
        if ($type === 'teacher') {
            $this->useTeacher();
        }
        $url = '/profiles/'.$type.'/'.$this->userId;
        $this->withoutHeader('Authorization')->getJson($url)->assertOk()
            ->assertJsonPath('profile.youtube_url', null)
            ->assertJsonPath('profile.linkedin_url', null);

        $youtube = 'https://www.youtube.com/@example';
        $linkedin = 'https://www.linkedin.com/in/example';
        $data = ['youtube_url' => $youtube, 'linkedin_url' => $linkedin];
        DB::table($type.'_profiles')->where('user_id', $this->userId)->update($data);

        $response = $this->getJson($url)->assertOk()
            ->assertJsonPath('profile.youtube_url', $youtube);
        $response->assertJsonPath('profile.linkedin_url', $linkedin);
    }

    public function test_public_profile_subjects_preserve_database_names_with_ampersands_and_slashes(): void
    {
        $domain = DB::table('subject_domains')->insertGetId(['name' => 'Subject name contract']);
        $names = ['PTE (English Test for Visa & Immigration)', 'Vedic Astrology / Kundli'];
        foreach ($names as $name) {
            $subjectId = DB::table('subjects')->insertGetId(['domain_id' => $domain, 'name' => $name]);
            DB::table('profile_subjects')->insert(['profile_type' => 'institute', 'profile_id' => $this->userId, 'subject_id' => $subjectId]);
        }

        $response = $this->withoutHeader('Authorization')->getJson('/profiles/institute/'.$this->userId)
            ->assertOk()->assertJsonCount(2, 'subjects');
        $this->assertEqualsCanonicalizing($names, array_column($response->json('subjects'), 'name'));
    }

    public function test_institute_step_five_saves_linkedin_link(): void
    {
        $linkedin = 'https://www.linkedin.com/company/example-academy';

        $this->patchJson('/profiles/me/steps/5', ['linkedinUrl' => $linkedin])->assertOk()
            ->assertJsonPath('profileDraft.steps.4.data.linkedinUrl', $linkedin);
        $this->assertDatabaseHas('institute_profiles', ['user_id' => $this->userId, 'linkedin_url' => $linkedin]);
    }

    #[DataProvider('providers')]
    public function test_step_five_saves_restores_and_clears_youtube_without_overwriting_story(string $type): void
    {
        if ($type === 'teacher') {
            $this->useTeacher();
        }
        $table = $type.'_profiles';
        $story = $type === 'teacher' ? 'bio' : 'description';
        DB::table($table)->where('user_id', $this->userId)->update([$story => 'Existing profile story remains unchanged.']);
        $url = 'https://www.youtube.com/@example';
        $this->patchJson('/profiles/me/steps/5', ['youtubeUrl' => $url])->assertOk()
            ->assertJsonPath('profileDraft.steps.4.data.youtubeUrl', $url);
        $this->getJson('/profiles/me')->assertOk()->assertJsonPath('profile.youtube_url', $url)
            ->assertJsonPath('profileDraft.steps.4.data.youtubeUrl', $url);
        $this->assertDatabaseHas($table, ['user_id' => $this->userId, $story => 'Existing profile story remains unchanged.', 'youtube_url' => $url]);
        $this->assertDatabaseHas('business_activity', ['event' => $type.'.youtube_link_updated', 'entity_id' => $this->userId, 'version' => 1]);
        $this->patchJson('/profiles/me/steps/5', ['youtubeUrl' => 'https://youtube.com.evil.test/channel'])->assertUnprocessable()
            ->assertJsonValidationErrors('youtubeUrl');
        $this->assertDatabaseHas($table, ['user_id' => $this->userId, 'youtube_url' => $url]);
        $this->putJson('/profiles/me', ['youtubeUrl' => null])->assertOk();
        $this->getJson('/profiles/me')->assertOk()->assertJsonPath('profile.youtube_url', null)
            ->assertJsonPath('profileDraft.steps.4.data.youtubeUrl', null);
        $events = DB::table('business_activity')->where('entity_id', $this->userId)->where('event', $type.'.youtube_link_updated')->get();
        $this->assertCount(2, $events);
        $this->assertSame(['has_link' => true], json_decode($events[0]->after_data, true));
        $this->assertSame(['has_link' => false], json_decode($events[1]->after_data, true));
    }

    #[DataProvider('providers')]
    public function test_youtube_link_and_history_roll_back_together(string $type): void
    {
        if ($type === 'teacher') {
            $this->useTeacher();
        }
        DB::listen(function ($query) use ($type): void {
            if (str_contains($query->sql, 'insert into `business_activity`') && in_array($type.'.youtube_link_updated', $query->bindings, true)) {
                throw new \RuntimeException('History unavailable');
            }
        });
        $this->patchJson('/profiles/me/steps/5', ['youtubeUrl' => 'https://youtu.be/example'])->assertStatus(500);
        $this->assertDatabaseHas($type.'_profiles', ['user_id' => $this->userId, 'youtube_url' => null]);
        $this->assertDatabaseMissing('business_activity', ['entity_id' => $this->userId, 'event' => $type.'.youtube_link_updated']);
    }

    public static function subjectLimitCases(): array
    {
        return [['teacher', false], ['institute', false], ['institute', true]];
    }

    #[DataProvider('subjectLimitCases')]
    public function test_only_bsl_institutes_can_save_more_than_five_subjects(string $type, bool $bsl): void
    {
        if ($type === 'teacher') {
            $this->useTeacher();
        }
        // Official verification alone must not exempt a normal institute.
        DB::table('institute_profiles')->where('user_id', $this->userId)
            ->update(['is_bsl' => $bsl, 'is_bsl_official' => true]);
        $domain = DB::table('subjects')->where('id', $this->subjectId)->value('domain_id');
        $ids = [$this->subjectId];
        for ($index = 1; $index < 6; $index++) {
            $ids[] = DB::table('subjects')->insertGetId(['domain_id' => $domain, 'name' => 'Limit course '.$index, 'is_bsl' => true]);
        }
        $field = $type === 'teacher' ? 'primarySubjects' : 'subjectIds';
        foreach (['/profiles/me/steps/2', '/profiles/me'] as $endpoint) {
            $method = str_contains($endpoint, '/steps/') ? 'patchJson' : 'putJson';
            $response = $this->$method($endpoint, [$field => $ids, 'is_bsl' => true]);
            if ($bsl) {
                $response->assertOk();
                $this->assertSame(6, DB::table('profile_subjects')->where('profile_type', $type)->where('profile_id', $this->userId)->count());
            } else {
                $response->assertUnprocessable()->assertJsonValidationErrors($field);
            }
        }
        $response = $this->patchJson('/profiles/me/steps/2', [
            $field => array_slice($ids, 0, 5), 'otherSubjects' => ['Limit Custom Course'],
        ]);
        if ($bsl) {
            $response->assertOk();
            $this->assertSame(5, DB::table('profile_subjects')->where('profile_type', $type)->where('profile_id', $this->userId)->count());
        } else {
            $response->assertUnprocessable()->assertJsonValidationErrors('otherSubjects');
            $this->assertDatabaseMissing('subjects', ['name' => 'Limit Custom Course']);
        }
        $this->$method('/profiles/me', [$field => array_slice($ids, 0, 5)])->assertOk();
    }

    #[DataProvider('providers')]
    public function test_subject_editor_accepts_custom_courses_and_reuses_numeric_ids(string $type): void
    {
        if ($type === 'teacher') {
            $this->useTeacher();
        }
        $this->patchJson('/profiles/me/steps/2', ['otherSubjects' => ['Editor Custom Course']])->assertOk();
        $this->assertDatabaseMissing('subjects', ['name' => 'Editor Custom Course']);
        $this->assertDatabaseMissing('profile_subjects', ['profile_type' => $type, 'profile_id' => $this->userId]);
        $pending = DB::table('custom_subject_requests')->where('user_id', $this->userId)->where('name', 'Editor Custom Course')->value('id');
        app(CustomSubjectApproval::class)->review($pending, 'approved');
        $id = DB::table('subjects')->where('name', 'Editor Custom Course')->value('id');
        $this->assertDatabaseHas('profile_subjects', ['profile_type' => $type, 'profile_id' => $this->userId, 'subject_id' => $id]);
        $field = $type === 'teacher' ? 'primarySubjects' : 'subjectIds';
        $this->putJson('/profiles/me', [$field => [$this->subjectId], 'otherSubjects' => ['editor custom course']])->assertOk();
        $this->assertSame(2, DB::table('profile_subjects')->where('profile_type', $type)->where('profile_id', $this->userId)->count());
        $this->assertSame(1, DB::table('subjects')->whereRaw('LOWER(name) = ?', ['editor custom course'])->count());
    }

    #[DataProvider('providers')]
    public function test_pending_custom_courses_stay_out_of_catalogue_and_owner_profile_until_admin_approves(string $type): void
    {
        if ($type === 'teacher') {
            $this->useTeacher();
        }
        $field = $type === 'teacher' ? 'primarySubjects' : 'subjectIds';
        $this->patchJson('/profiles/me/steps/2', [$field => [$this->subjectId], 'otherSubjects' => ['Pending Approval Course']])
            ->assertOk()->assertJsonPath('customCoursesPendingApproval', true);
        $this->getJson('/subjects')->assertOk()->assertDontSee('Pending Approval Course');
        $this->getJson('/profiles/me')->assertOk()->assertDontSee('Pending Approval Course');
        $id = DB::table('custom_subject_requests')->where('user_id', $this->userId)->value('id');
        $this->patch('/admin/moderation/course-requests/'.$id, ['status' => 'approved'])->assertRedirect(route('admin.login'));
        $this->withSession(['admin_authenticated' => true])->get('/admin/moderation/course-requests')->assertOk()->assertSee('Pending Approval Course');
        $this->patch('/admin/moderation/course-requests/'.$id, ['status' => 'approved'])->assertRedirect();
        $this->getJson('/subjects')->assertOk()->assertSee('Pending Approval Course');
        $this->getJson('/profiles/me')->assertOk()->assertSee('Pending Approval Course');
        $this->assertDatabaseHas('custom_subject_requests', ['id' => $id, 'status' => 'approved']);
        $this->assertDatabaseHas('admin_report_access_log', ['report' => 'custom-course-requests', 'record_id' => $id, 'action' => 'course-request-approved']);
        $this->patch('/admin/moderation/course-requests/'.$id, ['status' => 'approved'])->assertRedirect();
        $this->assertSame(1, DB::table('business_activity')->where('event', 'course_request.reviewed')->where('entity_id', $id)->count());
    }

    #[DataProvider('providers')]
    public function test_rejected_or_cancelled_course_requests_never_create_a_subject(string $type): void
    {
        if ($type === 'teacher') {
            $this->useTeacher();
        }
        $field = $type === 'teacher' ? 'primarySubjects' : 'subjectIds';
        $this->patchJson('/profiles/me/steps/2', [$field => [$this->subjectId], 'otherSubjects' => ['Rejected Course']])->assertOk();
        $id = DB::table('custom_subject_requests')->where('user_id', $this->userId)->value('id');
        $this->withSession(['admin_authenticated' => true])->patch('/admin/moderation/course-requests/'.$id, ['status' => 'rejected'])->assertRedirect();
        $this->assertDatabaseMissing('subjects', ['name' => 'Rejected Course']);
        $this->getJson('/profiles/me')->assertOk()->assertDontSee('Rejected Course');
        $this->patchJson('/profiles/me/steps/2', [$field => [$this->subjectId], 'otherSubjects' => ['Rejected Course']])->assertOk();
        $this->patchJson('/profiles/me/steps/2', [$field => [$this->subjectId]])->assertOk();
        $this->assertDatabaseHas('custom_subject_requests', ['id' => $id, 'status' => 'cancelled']);
        $this->assertFalse(app(CustomSubjectApproval::class)->review($id, 'approved'));
        $this->assertDatabaseMissing('subjects', ['name' => 'Rejected Course']);
    }

    public function test_course_approval_rolls_back_catalogue_selection_and_decision_when_history_fails(): void
    {
        $this->patchJson('/profiles/me/steps/2', ['otherSubjects' => ['Atomic Course']])->assertOk();
        $id = DB::table('custom_subject_requests')->where('user_id', $this->userId)->value('id');
        DB::listen(function ($query): void {
            if (str_contains($query->sql, 'insert into `business_activity`') && in_array('course_request.reviewed', $query->bindings, true)) {
                throw new \RuntimeException('History unavailable');
            }
        });
        $this->withSession(['admin_authenticated' => true])->patch('/admin/moderation/course-requests/'.$id, ['status' => 'approved'])->assertStatus(500);
        $this->assertDatabaseMissing('subjects', ['name' => 'Atomic Course']);
        $this->assertDatabaseMissing('profile_subjects', ['profile_id' => $this->userId]);
        $this->assertDatabaseHas('custom_subject_requests', ['id' => $id, 'status' => 'pending', 'subject_id' => null]);
    }

    private function saveThree(string $type): void
    {
        $this->patchJson('/profiles/me/steps/1', ['fullName' => 'Saved Academy', 'listingName' => 'Public Academy', 'contactPerson' => 'Asha Sharma'])
            ->assertOk()->assertJsonPath('profileDraft.nextStep', 2)
            ->assertJsonPath('profileDraft.steps.0.step', 1)->assertJsonPath('profileDraft.steps.0.data.fullName', 'Saved Academy');
        $this->patchJson('/profiles/me/steps/2', [$type === 'teacher' ? 'primarySubjects' : 'subjectIds' => [$this->subjectId]])
            ->assertOk()->assertJsonPath('profileDraft.nextStep', 3);
        $this->patchJson('/profiles/me/steps/3', ['lessonModes' => ['online'], 'city' => 'Kanpur', 'district' => 'Kanpur Nagar', 'countryCode' => 'IN'])
            ->assertOk()->assertJsonPath('profileDraft.nextStep', 4);
    }

    #[DataProvider('providers')]
    public function test_shared_endpoints_save_resume_and_publish_each_provider(string $type): void
    {
        if ($type === 'teacher') {
            $this->useTeacher();
        }
        $this->saveThree($type);
        $this->travel(1)->days();
        $this->getJson('/profiles/me')->assertOk()->assertJsonPath('profileDraft.completedSteps', [1, 2, 3])
            ->assertJsonPath('profileDraft.nextStep', 4)->assertJsonPath('profileComplete', false)
            ->assertJsonPath('user.full_name', 'Saved Academy')->assertJsonPath('profile.listing_name', 'Public Academy')
            ->assertJsonPath('subjects.0.id', $this->subjectId)->assertJsonPath('webPageUrl', null)
            ->assertJsonCount(6, 'profileDraft.steps')->assertJsonPath('profileDraft.steps.0.data.listingName', 'Public Academy')
            ->assertJsonPath('profileDraft.steps.1.data.'.($type === 'teacher' ? 'primarySubjects' : 'subjectIds'), [$this->subjectId])
            ->assertJsonPath('profileDraft.steps.2.data.city', 'Kanpur')->assertJsonPath('profileDraft.steps.3.completed', false);
        $this->getJson('/auth/session')->assertOk()->assertJsonPath('profileDraft.nextStep', 4)->assertJsonPath('profileComplete', false)
            ->assertJsonCount(6, 'profileDraft.steps')->assertJsonPath('profileDraft.steps.2.data.city', 'Kanpur');
        $this->travelBack();
        $this->patchJson('/profiles/me/steps/4', [$type === 'teacher' ? 'ratePerHour' : 'startingRate' => 600, 'currency' => 'INR', 'trialDays' => 2])
            ->assertOk()->assertJsonPath('profileDraft.nextStep', 5);
        $this->patchJson('/profiles/me/steps/5', [$type === 'teacher' ? 'bio' : 'description' => str_repeat('a', 20)])
            ->assertOk()->assertJsonPath('profileDraft.nextStep', 6);
        $published = $this->postJson('/profiles/me/publish', ['agreeToTerms' => true])->assertOk()
            ->assertJsonPath('profileComplete', true)->assertJsonPath('profileDraft.status', 'published')
            ->assertJsonPath('profileDraft.nextStep', null)->assertJsonPath('profileDraft.completedSteps', [1, 2, 3, 4, 5, 6])
            ->assertJsonPath('profileDraft.steps.5.completed', true)->assertJsonPath('profileDraft.steps.5.data.agreeToTerms', true)
            ->assertJsonPath('profileDraft.steps.3.data.'.($type === 'teacher' ? 'ratePerHour' : 'startingRate'), '600.00');
        $this->assertNotNull($published->json($type === 'teacher' ? 'teacherProfileUrl' : 'instituteProfileUrl'));
        $this->getJson('/auth/session')->assertOk()->assertJsonPath('profileComplete', true)->assertJsonPath('publicProfilePublished', true);
        $this->assertDatabaseHas('business_activity', ['event' => $type.'.profile_published', 'entity_id' => (string) $this->userId]);
        $events = DB::table('business_activity')->where('entity_id', (string) $this->userId)->where('event', $type.'.profile_draft_saved')->get();
        $this->assertCount(5, $events);
        foreach ($events as $event) {
            $this->assertSame(1, $event->version);
            $this->assertEqualsCanonicalizing(['step', 'completed_steps', 'next_step'], array_keys(json_decode($event->after_data, true)));
        }

        $this->assertDatabaseHas('profile_subjects', ['profile_type' => $type, 'profile_id' => $this->userId, 'subject_id' => $this->subjectId]);
        if ($type === 'institute') {
            $this->get($published->json('instituteProfileUrl'))->assertOk()->assertSee('Public Academy');
            $this->getJson('/teacher/profile')->assertForbidden();
        } else {
            $this->getJson('/teacher/profile')->assertOk()->assertJsonPath('profileDraft.nextStep', null);
        }
    }

    #[DataProvider('providers')]
    public function test_about_me_has_consistent_character_limits_for_each_save_endpoint(string $type): void
    {
        if ($type === 'teacher') {
            $this->useTeacher();
        }
        $story = $type === 'teacher' ? 'bio' : 'description';
        foreach ([['PATCH', '/profiles/me/steps/5'], ['PUT', '/profiles/me']] as [$method, $path]) {
            foreach ([19, 1001] as $length) {
                $this->json($method, $path, [$story => str_repeat('é', $length)])
                    ->assertUnprocessable()->assertJsonValidationErrors($story);
            }
            foreach ([20, 1000] as $length) {
                $this->json($method, $path, [$story => str_repeat('é', $length)])->assertOk();
                $this->assertDatabaseHas($type.'_profiles', ['user_id' => $this->userId, $story => str_repeat('é', $length)]);
            }
        }
        foreach ([19, 1001] as $length) {
            DB::table($type.'_profiles')->where('user_id', $this->userId)->update([$story => str_repeat('é', $length)]);
            $this->postJson('/profiles/me/publish', ['agreeToTerms' => true])->assertUnprocessable()
                ->assertJsonPath('missingFields', fn ($fields) => in_array($story, $fields, true));
        }
    }

    #[DataProvider('providers')]
    public function test_admin_about_me_uses_character_limits_without_word_limit(string $type): void
    {
        if ($type === 'teacher') {
            $this->useTeacher();
        }
        $field = $type === 'teacher' ? 'bio' : 'description';
        $section = $type === 'teacher' ? 'teachers' : 'institutes';
        $this->withSession(['admin_authenticated' => true]);
        $body = ['full_name' => 'Example Provider', 'email' => 'admin-edit@example.test', 'phone' => null];
        foreach ([19, 1001] as $length) {
            $this->put('/admin/'.$section.'/'.$this->userId, [...$body, $field => str_repeat('é', $length)])
                ->assertSessionHasErrors($field);
        }
        foreach ([str_repeat('é', 20), str_repeat('word ', 200)] as $text) {
            $this->put('/admin/'.$section.'/'.$this->userId, [...$body, $field => $text])->assertSessionHasNoErrors();
            $this->assertDatabaseHas($type.'_profiles', ['user_id' => $this->userId, $field => trim($text)]);
        }
    }

    public function test_invalid_fields_and_incomplete_publication_do_not_advance_or_publish(): void
    {
        $this->patchJson('/profiles/me/steps/2', ['subjectIds' => []])->assertUnprocessable();
        $this->patchJson('/profiles/me/steps/2', ['primarySubjects' => [$this->subjectId]])->assertUnprocessable();
        $this->patchJson('/profiles/me/steps/5', ['description' => ['invalid']])->assertUnprocessable();
        $this->patchJson('/profiles/me/steps/5', ['description' => 'Too short'])->assertUnprocessable();
        $this->patchJson('/profiles/me/steps/4', ['startingRate' => -1])->assertUnprocessable();
        $this->patchJson('/profiles/me/steps/3', ['latitude' => 10])->assertUnprocessable();
        $this->postJson('/profiles/me/publish', ['agreeToTerms' => false])->assertUnprocessable();
        $this->postJson('/profiles/me/publish', ['agreeToTerms' => true])->assertUnprocessable()->assertJsonFragment(['contactPerson']);
        $this->getJson('/profiles/me')->assertOk()->assertJsonPath('profileDraft.completedSteps', [])
            ->assertJsonPath('profileDraft.lastSavedAt', null)->assertJsonPath('profileComplete', false);
        $this->assertSame(0, DB::table('business_activity')->where('entity_id', (string) $this->userId)->count());
    }

    public function test_progress_is_owned_by_the_bearer_and_privileged_fields_are_ignored(): void
    {
        $this->patchJson('/profiles/me/steps/1', ['listingName' => 'Saved Academy', 'userId' => 1, 'accountType' => 'teacher',
            'is_profile_complete' => true, 'completedSteps' => [1, 2, 3, 4, 5], 'institute_type' => 'bsl_direct', 'is_bsl_official' => true])->assertOk()
            ->assertJsonPath('profileDraft.completedSteps', [1]);
        $this->assertDatabaseHas('institute_profiles', ['user_id' => $this->userId, 'institute_type' => 'independent', 'is_bsl_official' => false, 'is_profile_complete' => false]);
        $this->assertDatabaseMissing('teacher_profiles', ['user_id' => $this->userId]);
        $this->patchJson('/profiles/me/steps/4', ['trialDays' => 3])->assertOk()->assertJsonPath('profileDraft.nextStep', 2);
        $this->patchJson('/profiles/me/steps/1', ['listingName' => 'Revised Academy'])->assertOk()->assertJsonPath('profileDraft.completedSteps', [1, 4]);
    }

    public function test_registration_role_and_authentication_gates_are_enforced(): void
    {
        DB::table('users')->where('id', $this->userId)->update(['profile_completed_at' => null]);
        $this->patchJson('/profiles/me/steps/1', ['fullName' => 'Academy'])->assertStatus(409);
        $this->postJson('/profiles/me/publish', ['agreeToTerms' => true])->assertStatus(409);
        DB::table('users')->where('id', $this->userId)->update(['account_type' => 'learner']);
        $this->getJson('/profiles/me')->assertForbidden();
        $this->patchJson('/profiles/me/steps/1', ['fullName' => 'Student'])->assertForbidden();
        $this->postJson('/profiles/me/publish', ['agreeToTerms' => true])->assertForbidden();
        $this->postJson('/profiles/me/photo')->assertForbidden();
        $this->patchJson('/profiles/me/steps/6', ['agreeToTerms' => true])->assertNotFound();
        $this->withHeader('Authorization', '');
        $this->getJson('/profiles/me')->assertUnauthorized();
        $this->patchJson('/profiles/me/steps/1', ['fullName' => 'Academy'])->assertUnauthorized();
        $this->postJson('/profiles/me/publish', ['agreeToTerms' => true])->assertUnauthorized();
        $this->postJson('/profiles/me/photo')->assertUnauthorized();
    }

    #[DataProvider('failureEvents')]
    public function test_history_failure_rolls_back_profile_progress_and_publication(string $event): void
    {
        if ($event === 'institute.profile_published') {
            $this->saveThree('institute');
            $this->patchJson('/profiles/me/steps/5', ['description' => str_repeat('Experienced instructors guide students through practice and clear feedback daily. ', 10)])->assertOk();
        }
        $before = DB::table('institute_profiles')->where('user_id', $this->userId)->first();
        $terms = DB::table('users')->where('id', $this->userId)->value('terms_accepted_at');
        DB::listen(function ($query) use ($event): void {
            if (str_contains($query->sql, 'insert into `business_activity`') && in_array($event, $query->bindings, true)) {
                throw new \RuntimeException('History unavailable');
            }
        });
        if ($event === 'institute.profile_published') {
            $this->postJson('/profiles/me/publish', ['agreeToTerms' => true])->assertStatus(500);
        } else {
            $this->patchJson('/profiles/me/steps/1', ['fullName' => 'Must roll back', 'listingName' => 'Must roll back'])->assertStatus(500);
        }
        $after = DB::table('institute_profiles')->where('user_id', $this->userId)->first();
        $this->assertEquals($before, $after);
        $this->assertDatabaseHas('users', ['id' => $this->userId, 'full_name' => $event === 'institute.profile_published' ? 'Saved Academy' : 'Example Academy', 'terms_accepted_at' => $terms]);
    }

    public static function failureEvents(): array
    {
        return [['institute.profile_draft_saved'], ['institute.profile_published']];
    }

    public function test_institute_draft_web_page_is_hidden_until_publish(): void
    {
        $this->saveThree('institute');
        $slug = DB::table('institute_profiles')->where('user_id', $this->userId)->value('slug');
        $this->assertNotNull($slug);
        $this->get('/site/institute/'.$slug)->assertNotFound();
        $this->getJson('/auth/session')->assertOk()->assertJsonPath('instituteProfileUrl', null);
    }

    #[DataProvider('providers')]
    public function test_provider_photo_is_visible_immediately_without_advancing_draft(string $type): void
    {
        if ($type === 'teacher') {
            $this->useTeacher();
        }
        Storage::fake('public');
        $image = UploadedFile::fake()->createWithContent('avatar.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII='));
        $this->postJson('/profiles/me/photo', ['image' => $image])->assertCreated()->assertJsonPath('user.avatar_status', 'approved');
        $this->getJson('/profiles/me')->assertOk()->assertJsonPath('profileDraft.completedSteps', []);
        $this->assertDatabaseHas('business_activity', ['event' => $type.'.avatar_submitted', 'entity_id' => (string) $this->userId]);
    }

    public function test_teacher_primary_subject_is_saved_restored_and_preserved_by_legacy_requests(): void
    {
        $this->useTeacher();
        $other = DB::table('subjects')->insertGetId(['domain_id' => DB::table('subjects')->where('id', $this->subjectId)->value('domain_id'), 'name' => 'Another subject']);
        $this->patchJson('/teacher/profile/steps/2', ['primarySubjects' => [$this->subjectId, $other], 'primarySubjectId' => $other])
            ->assertOk()->assertJsonPath('primarySubjectId', $other)
            ->assertJsonPath('profileDraft.steps.1.data.primarySubjectId', $other);
        $this->assertSame(2, DB::table('profile_subjects')->where('profile_type', 'teacher')->where('profile_id', $this->userId)->count());
        $this->getJson('/teacher/profile')->assertOk()->assertJsonPath('profile.primary_subject_id', $other);
        $this->patchJson('/profiles/me/steps/2', ['primarySubjects' => [$other, $this->subjectId]])
            ->assertOk()->assertJsonPath('primarySubjectId', $other);
        $this->patchJson('/teacher/profile/steps/2', ['primarySubjects' => [$this->subjectId]])
            ->assertUnprocessable()->assertJsonValidationErrors('primarySubjectId');
        $this->patchJson('/teacher/profile/steps/2', ['primarySubjects' => [$this->subjectId], 'primarySubjectId' => $this->subjectId])
            ->assertOk()->assertJsonPath('primarySubjectId', $this->subjectId);
        $this->assertSame(2, DB::table('business_activity')->where('event', 'teacher.primary_subject_changed')->where('entity_id', $this->userId)->count());
        $report = '/admin/reports/teacher-profiles?user='.$this->userId;
        $this->get($report)->assertRedirect('/admin/login');
        $this->get($report.'&export=1')->assertRedirect('/admin/login');
        $this->withSession(['admin_authenticated' => true])->get($report)->assertOk()->assertSee('primary subject id');
        $rows = array_map('str_getcsv', preg_split('/\r?\n/', trim($this->get($report.'&export=1')->assertOk()->streamedContent())));
        $columns = array_flip($rows[0]);
        $this->assertCount(2, $rows);
        $this->assertSame((string) $this->subjectId, $rows[1][$columns['primary_subject_id']]);
        $this->assertDatabaseHas('admin_report_access_log', ['report' => 'teacher-profiles', 'action' => 'export']);
    }

    public function test_primary_history_failure_rolls_back_subject_replacement_and_progress(): void
    {
        $this->useTeacher();
        $this->app->instance(BusinessActivityRecorder::class, new class
        {
            public function record(...$arguments): never
            {
                throw new \RuntimeException('Primary history unavailable');
            }
        });
        $this->patchJson('/teacher/profile/steps/2', ['primarySubjects' => [$this->subjectId], 'primarySubjectId' => $this->subjectId])->assertStatus(500);
        $this->assertDatabaseHas('teacher_profiles', ['user_id' => $this->userId, 'primary_subject_id' => null]);
        $this->assertDatabaseMissing('profile_subjects', ['profile_type' => 'teacher', 'profile_id' => $this->userId]);
        $this->assertDatabaseMissing('business_activity', ['event' => 'teacher.primary_subject_changed', 'entity_id' => $this->userId]);
        $this->getJson('/teacher/profile')->assertOk()->assertJsonPath('profileDraft.completedSteps', []);
    }

    public function test_institute_reports_filter_export_and_audit_draft_progress(): void
    {
        $this->saveThree('institute');
        $path = '/admin/reports/institute-profiles?user='.$this->userId.'&q=Public%20Academy';
        $this->get($path)->assertRedirect('/admin/login');
        $this->get($path.'&export=1')->assertRedirect('/admin/login');
        $before = DB::table('admin_report_access_log')->where('report', 'institute-profiles')->count();
        $this->withSession(['admin_authenticated' => true])->get($path)->assertOk()->assertSee('completed profile steps')->assertSee('Public Academy');
        $rows = array_map('str_getcsv', preg_split('/\r?\n/', trim($this->get($path.'&export=1')->assertOk()->streamedContent())));
        $this->assertCount(2, $rows);
        $columns = array_flip($rows[0]);
        $this->assertSame([1, 2, 3], json_decode($rows[1][$columns['completed_profile_steps']], true));
        $this->assertSame((string) $this->userId, $rows[1][$columns['user_id']]);
        $this->assertSame('Asha Sharma', $rows[1][$columns['contact_person']]);
        $this->assertSame($before + 2, DB::table('admin_report_access_log')->where('report', 'institute-profiles')->count());
    }
}
