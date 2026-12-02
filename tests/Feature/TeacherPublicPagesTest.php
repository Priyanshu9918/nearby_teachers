<?php

namespace Tests\Feature;

use App\Reporting\BusinessActivityRecorder;
use App\Services\InstitutePublicPages;
use App\Services\SeoDirectory;
use App\Services\SeoMaintenance;
use App\Services\TeacherPrimarySubject;
use App\Services\TeacherPublicPages;
use App\Support\PublicLanguages;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\NumericTestIds;
use Tests\TestCase;

class TeacherPublicPagesTest extends TestCase
{
    private bool $transactionStarted = false;

    private array $subjects;

    protected function setUp(): void
    {
        parent::setUp();
        $database = getenv('REPORTING_TEST_DATABASE');
        if (! $database) {
            $this->markTestSkipped('Set REPORTING_TEST_DATABASE to a disposable MySQL database ending in _test.');
        }
        $this->assertStringEndsWith('_test', $database);
        config(['database.default' => 'mysql', 'database.connections.mysql.url' => null,
            'database.connections.mysql.database' => $database, 'seo.public_url' => 'http://localhost', 'app.url' => 'http://localhost']);
        $this->app['url']->forceRootUrl('http://localhost');
        DB::purge('mysql');
        Artisan::call('migrate', ['--force' => true]);
        DB::beginTransaction();
        $this->transactionStarted = true;
        $domain = DB::table('subject_domains')->insertGetId(['name' => 'International SEO test']);
        foreach (['Maths', 'English', 'Physics', 'Chemistry', 'Hindi', 'IELTS'] as $name) {
            $this->subjects[$name] = DB::table('subjects')->insertGetId(['domain_id' => $domain, 'name' => $name]);
        }
    }

    protected function tearDown(): void
    {
        if ($this->transactionStarted) {
            DB::rollBack();
        }
        parent::tearDown();
    }

    public function test_generated_subject_slugs_preserve_course_name_without_suffixes(): void
    {
        $domain = DB::table('subjects')->where('id', $this->subjects['Maths'])->value('domain_id');
        $subject = (object) [
            'id' => DB::table('subjects')->insertGetId(['domain_id' => $domain, 'name' => 'Mathematics']),
            'name' => 'Mathematics',
        ];
        $directory = app(SeoDirectory::class);
        foreach (['in', 'us', 'fr'] as $country) {
            $directory->seedRoutes($subject, $country);
        }
        $routes = DB::table('seo_subject_routes')->where('subject_id', $subject->id)->get();
        $this->assertNotEmpty($routes);
        foreach ($routes as $route) {
            $this->assertSame('mathematics', $route->city_slug);
            $this->assertSame('mathematics', $route->online_slug);
        }
        $directory->seedRoutes($subject, 'in');
        $this->assertSame($routes->count(), DB::table('seo_subject_routes')->where('subject_id', $subject->id)->count());
    }

    public function test_uncatalogued_teacher_subjects_generate_english_pages_and_can_be_reconciled(): void
    {
        $domain = DB::table('subjects')->where('id', $this->subjects['Maths'])->value('domain_id');
        $names = ['Algebra I & II', 'Assamese', 'AWS (Cloud Computing by Amazon)', 'Acting', 'Business Strategy'];
        foreach ($names as $name) {
            $this->subjects[$name] = DB::table('subjects')->insertGetId(['domain_id' => $domain, 'name' => $name]);
        }
        $profile = $this->teacher(subjects: $names, complete: false);
        DB::table('teacher_profiles')->where('user_id', $profile->user_id)->update([
            'is_profile_complete' => true, 'district' => 'Kanpur Nagar', 'locality' => 'Bithoor',
        ]);
        $this->artisan('seo:publish-profile', ['type' => 'teacher', 'user_id' => $profile->user_id])->assertSuccessful();
        $ids = array_map(fn ($name) => $this->subjects[$name], $names);
        $routes = DB::table('seo_subject_routes')->whereIn('subject_id', $ids)->get();
        $this->assertCount(5, $routes);
        $this->assertSame(['en'], $routes->pluck('language')->unique()->values()->all());
        $this->assertSame(5, DB::table('seo_directory_pages')->whereIn('subject_id', $ids)->count());
        $this->assertSame(5, DB::table('seo_location_pages')->whereIn('subject_id', $ids)->count());
        $this->get('/in/kanpur/algebra-i-ii')->assertOk();
        $this->get('/directory?lang=hi')->assertOk()->assertSee('बीजगणित I और II');
        $this->get('/in/kanpur/algebra-i-ii?lang=hi')->assertOk()->assertSee('बीजगणित I और II');
        $events = DB::table('business_activity')->where('event', 'seo.route_configured')->count();
        $this->artisan('seo:publish-profile', ['type' => 'teacher', 'user_id' => $profile->user_id])->assertSuccessful();
        $this->assertSame(5, DB::table('seo_subject_routes')->whereIn('subject_id', $ids)->count());
        $this->assertSame($events, DB::table('business_activity')->where('event', 'seo.route_configured')->count());
    }

    public function test_fallback_routes_preserve_slug_ownership_and_rollback_history(): void
    {
        $domain = DB::table('subjects')->where('id', $this->subjects['Maths'])->value('domain_id');
        $directory = app(SeoDirectory::class);
        DB::beginTransaction();
        $first = (object) ['id' => DB::table('subjects')->insertGetId(['domain_id' => $domain, 'name' => 'Acting']), 'name' => 'Acting'];
        $second = (object) ['id' => DB::table('subjects')->insertGetId(['domain_id' => $domain, 'name' => 'Acting!']), 'name' => 'Acting!'];
        $before = DB::table('business_activity')->where('event', 'seo.route_configured')->count();
        try {
            $directory->seedRoutes($first, 'in');
            $directory->seedRoutes($second, 'in');
            $this->assertSame($first->id, (int) DB::table('seo_subject_routes')->where('country', 'in')->where('language', 'en')->where('city_slug', 'acting')->value('subject_id'));
            $this->assertSame(0, DB::table('seo_subject_routes')->where('subject_id', $second->id)->count());
            $this->assertSame($before + 1, DB::table('business_activity')->where('event', 'seo.route_configured')->count());
        } finally {
            DB::rollBack();
        }
        $this->assertSame(0, DB::table('seo_subject_routes')->where('subject_id', $first->id)->count());
        $this->assertSame($before, DB::table('business_activity')->where('event', 'seo.route_configured')->count());
    }

    private function teacher(string $name = 'Asha Sharma', string $city = 'Kanpur', ?string $country = 'India', array $subjects = ['Maths'], array $modes = ['online'], bool $complete = true): object
    {
        $id = NumericTestIds::next();
        DB::table('users')->insert(['id' => $id, 'account_type' => 'teacher', 'full_name' => $name,
            'phone_verified_at' => now(), 'profile_completed_at' => now()]);
        DB::table('teacher_profiles')->insert(['id' => NumericTestIds::next(), 'user_id' => $id,
            'is_profile_complete' => $complete,
            'slug' => 'legacy-'.$id, 'bio' => '<b>Patient teacher</b>', 'city' => $city, 'country' => $country,
            'lesson_modes' => json_encode($modes), 'rate_per_hour' => 500, 'currency' => 'INR',
            'linkedin_url' => 'https://www.linkedin.com/in/asha', 'address_text' => 'PRIVATE HOUSE 99',
            'postal_code' => 'PRIVATE-PIN', 'location_details' => '{"private":"DO NOT EXPOSE"}']);
        foreach ($subjects as $subject) {
            DB::table('profile_subjects')->insert(['profile_type' => 'teacher', 'profile_id' => $id, 'subject_id' => $this->subjects[$subject]]);
        }
        app(TeacherPublicPages::class)->publish($id, $id);

        return DB::table('teacher_profiles')->where('user_id', $id)->first();
    }

    private function institute(string $name = 'Bright Academy', string $city = 'Kanpur', ?string $country = 'India', array $subjects = ['Maths'], array $modes = ['online'], bool $complete = true): object
    {
        $id = NumericTestIds::next();
        DB::table('users')->insert(['id' => $id, 'account_type' => 'institute', 'full_name' => $name,
            'phone_verified_at' => now(), 'profile_completed_at' => now()]);
        DB::table('institute_profiles')->insert(['id' => NumericTestIds::next(), 'user_id' => $id,
            'is_profile_complete' => $complete, 'slug' => 'legacy-'.$id, 'listing_name' => $name,
            'description' => str_repeat('A welcoming institute for learners. ', 4), 'city' => $city,
            'country' => $country, 'district' => 'Kanpur Nagar', 'locality' => 'Bithoor',
            'lesson_modes' => json_encode($modes), 'starting_rate' => 700, 'currency' => 'INR']);
        foreach ($subjects as $subject) {
            DB::table('profile_subjects')->insert(['profile_type' => 'institute', 'profile_id' => $id, 'subject_id' => $this->subjects[$subject]]);
        }
        app(InstitutePublicPages::class)->publish($id, $id);

        return DB::table('institute_profiles')->where('user_id', $id)->first();
    }

    public function test_seo_lists_teachers_and_institutes_by_current_referral_points(): void
    {
        $teacher = $this->teacher(name: 'Referral Teacher');
        $institute = $this->institute(name: 'Referral Academy');
        DB::table('users')->where('id', $teacher->user_id)->update(['referral_points' => 30]);
        DB::table('users')->where('id', $institute->user_id)->update(['referral_points' => 10]);
        DB::table('institute_profiles')->where('user_id', $institute->user_id)->update(['is_bsl_official' => true]);
        $page = DB::table('seo_directory_pages')->where('kind', 'city')->first();
        $this->assertNotNull($page);
        $this->get($page->path)->assertOk()->assertSeeInOrder(['Referral Teacher', 'Referral Academy']);
        $this->get('/in')->assertOk()->assertSeeInOrder(['Referral Teacher', 'Referral Academy']);
        DB::table('users')->where('id', $institute->user_id)->update(['referral_points' => 50]);
        $this->get($page->path)->assertOk()->assertSeeInOrder(['Referral Academy', 'Referral Teacher']);
        $this->get('/in')->assertOk()->assertSeeInOrder(['Referral Academy', 'Referral Teacher']);
    }

    public function test_seo_pages_are_created_only_after_profile_completion(): void
    {
        $teacher = $this->teacher(complete: false);
        $this->assertNull($teacher->public_page_slug);
        $this->assertFalse((bool) $teacher->is_profile_complete);
        $this->get('/in/kanpur/maths-tuition')->assertNotFound();

        DB::table('teacher_profiles')->where('user_id', $teacher->user_id)->update(['is_profile_complete' => true]);
        app(TeacherPublicPages::class)->publish($teacher->user_id, $teacher->user_id);
        $published = DB::table('teacher_profiles')->where('user_id', $teacher->user_id)->first();
        $this->assertSame('asha-sharma-kanpur', $published->public_page_slug);
        $this->get('/in/kanpur/maths-tuition')->assertOk()->assertSee('Asha Sharma');
        $urls = TeacherPublicPages::urls($published);
        $this->assertSame('http://localhost/teacher/asha-sharma-maths-kanpur', $urls['webPageUrl']);
        $this->assertSame('http://localhost/teacher/asha-sharma-kanpur', $urls['teacherProfileUrl']);
    }

    public function test_location_directory_uses_short_paths_and_mobile_teacher_cards(): void
    {
        $teacher = $this->teacher();
        DB::table('teacher_profiles')->where('user_id', $teacher->user_id)->update([
            'district' => 'Kanpur Nagar', 'locality' => 'Bithoor',
        ]);
        app(TeacherPublicPages::class)->publish($teacher->user_id, $teacher->user_id);

        $paths = DB::table('seo_location_pages')->where('country', 'in')->where('language', 'en')->pluck('path')->all();
        $this->assertContains('/in', $paths);
        $this->assertContains('/in/kanpur-nagar', $paths);
        $this->assertContains('/in/kanpur-nagar/bithoor', $paths);
        $this->assertContains('/in/kanpur-nagar/bithoor/maths-tuition', $paths);
        $this->assertNotContains('/in/en/kanpur-nagar/bithoor', $paths);

        $page = $this->get('/in/kanpur-nagar/bithoor')->assertOk()
            ->assertSee('<h1>Teachers and institutes in Bithoor, Kanpur Nagar</h1>', false)
            ->assertSee('directory-search')->assertSee('Referral points:')
            ->assertSee('Maths')->assertSee('Get the app to contact')->assertSee('View profile');
        $this->assertStringNotContainsString('/in/en/', $page->getContent());
        $this->get('/in/hi/kanpur-nagar/bithoor')->assertStatus(301)
            ->assertRedirect('http://localhost/in/kanpur-nagar/bithoor?lang=hi');
        $this->get('/in/kanpur-nagar/bithoor?lang=hi')->assertOk()
            ->assertSee('<html lang="hi"', false)
            ->assertSee('<link rel="canonical" href="http://localhost/in/kanpur-nagar/bithoor">', false);
        $this->get('/in/kanpur-nagar/bithoor?mode=home_tuition')->assertOk()
            ->assertSee('No teachers or institutes match these filters.');
    }

    public function test_institutes_publish_after_completion_and_join_teacher_subject_and_location_pages(): void
    {
        $institute = $this->institute(subjects: ['Maths', 'English', 'Physics', 'Chemistry', 'Hindi'], complete: false);
        $this->assertNull($institute->public_page_slug);
        $this->get('/institute/'.$institute->slug)->assertNotFound();
        $this->get('/in/kanpur/maths-tuition')->assertNotFound();

        DB::table('institute_profiles')->where('user_id', $institute->user_id)->update(['is_profile_complete' => true]);
        app(InstitutePublicPages::class)->publish((int) $institute->user_id, (int) $institute->user_id);
        $published = DB::table('institute_profiles')->where('user_id', $institute->user_id)->first();
        $this->assertSame('bright-academy-kanpur', $published->public_page_slug);
        $this->get('/institute/'.$published->public_page_slug)->assertOk()->assertSee('Bright Academy')
            ->assertSee('Maths')->assertSee('Chemistry');
        $this->get('/in/kanpur/maths-tuition')->assertOk()->assertSee('Bright Academy')->assertSee('Institute')
            ->assertSee('directory-topbar')->assertSee('seo-language');
        $this->get('/in/kanpur-nagar/bithoor')->assertOk()->assertSee('Bright Academy');
        $this->get('/institute/'.$published->public_page_slug.'?lang=hi')->assertOk()
            ->assertSee('<html lang="hi"', false)->assertSee('भाषा');

        foreach (['Maths', 'English', 'Physics', 'Chemistry', 'Hindi'] as $subject) {
            $route = DB::table('seo_subject_routes')->where('country', 'in')->where('language', 'en')
                ->where('subject_id', $this->subjects[$subject])->first();
            $this->assertNotNull($route);
            $this->assertTrue(app(SeoDirectory::class)->pages()
                ->where('r.subject_id', $route->subject_id)->where('r.city_slug', 'kanpur')->exists());
        }
        $this->assertDatabaseHas('business_activity', [
            'event' => 'institute.seo_state_changed', 'entity_id' => $institute->user_id,
        ]);
    }

    public function test_one_teacher_page_all_subjects_privacy_and_old_routes_redirect(): void
    {
        $profile = $this->teacher(subjects: ['Maths', 'English', 'Physics', 'Chemistry', 'Hindi']);
        $urls = TeacherPublicPages::urls($profile);
        $this->assertSame('http://localhost/teacher/asha-sharma-kanpur', $urls['teacherSeoUrl']);
        $this->assertSame($urls['teacherSeoUrl'], $urls['teacherProfileUrl']);
        $this->get($urls['teacherSeoUrl'])->assertOk()->assertSee('<html lang="en"', false)
            ->assertSee('<link rel="canonical" href="'.$urls['teacherSeoUrl'].'">', false)
            ->assertSee('Maths')->assertSee('Physics')->assertSee('View LinkedIn')->assertSee('Download the app to message')
            ->assertSee('&lt;b&gt;Patient teacher&lt;/b&gt;', false)->assertSee('PRIVATE HOUSE 99')
            ->assertSee('PRIVATE-PIN')->assertDontSee('DO NOT EXPOSE')->assertDontSee('message or book');
        $this->get($urls['teacherSeoUrl'].'?lang=hi')->assertOk()->assertSee('<html lang="hi"', false)->assertSee('seo-language');
        foreach (['/site/teacher/'.$profile->slug, '/teachers/'.$profile->slug,
            '/teachers/old-subject-location-'.$profile->user_id.'/profile', '/site/teacher-profile/old-'.$profile->user_id] as $old) {
            $this->get($old)->assertStatus(301)->assertRedirect($urls['teacherProfileUrl']);
        }
    }

    public function test_long_legacy_subject_urls_are_preserved_without_truncation(): void
    {
        $teacher = $this->teacher();
        $old = str_repeat('long-subject-', 100).$teacher->user_id;
        DB::table('teacher_profiles')->where('user_id', $teacher->user_id)->update(['seo_slug' => $old]);
        app(TeacherPublicPages::class)->publish($teacher->user_id);
        $this->assertSame('/teachers/'.$old, DB::table('seo_urls')->where('path_hash', hash('sha256', '/teachers/'.$old))->value('path'));
        $this->get('/teachers/'.$old)->assertStatus(301)->assertRedirect('http://localhost/teacher/asha-sharma-kanpur');
    }

    public function test_listing_languages_share_the_short_canonical_url(): void
    {
        $this->teacher();
        $this->get('/in/kanpur/maths-tuition')->assertOk()->assertSee('Maths teachers and institutes in Kanpur')
            ->assertSee('Get the app to contact')->assertSee('directory-profile')
            ->assertSee('<link rel="canonical" href="http://localhost/in/kanpur/maths-tuition">', false)
            ->assertDontSee('hreflang=', false);
        $this->get('/in/hi/kanpur/maths-tuition')->assertStatus(301)
            ->assertRedirect('http://localhost/in/kanpur/maths-tuition?lang=hi');
        $this->get('/in/kanpur/maths-tuition?lang=hi')->assertOk()->assertSee('<html lang="hi"', false)
            ->assertSee('गणित')->assertSee('<link rel="canonical" href="http://localhost/in/kanpur/maths-tuition">', false)
            ->assertDontSee('hreflang=', false);
        $this->get('/directory?lang=hi')->assertOk()
            ->assertSee('गणित · Kanpur · IN')->assertSee('HI →');
        $this->get('/in/kanpur-nagar/bithoor?lang=hi')->assertOk()
            ->assertSee('गणित')->assertSee('ट्रायल उपलब्ध')
            ->assertSee('http://localhost/in/kanpur-nagar/bithoor/maths-tuition?lang=hi', false);
        $this->get('/in/en/kanpur/maths-tuition')->assertStatus(301)
            ->assertRedirect('http://localhost/in/kanpur/maths-tuition?lang=en');
        $this->get('/in/ja/kanpur/maths-tuition')->assertRedirect('http://localhost/in/kanpur/maths-tuition?lang=ja');
        foreach (PublicLanguages::codes() as $language) {
            $this->get('/in/kanpur/maths-tuition?lang='.$language)->assertOk()->assertSee('<html lang="'.$language.'"', false);
            $this->get('/in?lang='.$language)->assertOk()->assertSee('<html lang="'.$language.'"', false);
        }
        $this->get('/in/unknown/maths-tuition')->assertNotFound();
    }

    public function test_deleted_subject_pages_disappear_from_directory_location_and_sitemaps(): void
    {
        $this->teacher(subjects: ['Maths', 'English']);
        $this->institute(subjects: ['Maths', 'English']);
        $listing = '/in/kanpur/maths-tuition';
        $location = '/in/kanpur-nagar/bithoor/maths-tuition';
        $retained = DB::table('seo_directory_pages')->where('subject_id', $this->subjects['English'])->value('path');
        $this->get($listing)->assertOk();
        $this->assertTrue(DB::table('seo_directory_pages')->where('path', $listing)->exists());

        DB::table('subjects')->where('id', $this->subjects['Maths'])->delete();

        $this->get($listing)->assertNotFound();
        $this->get($location)->assertNotFound();
        $this->get('/directory')->assertOk()->assertDontSee($listing, false);
        $this->get($retained)->assertOk();
        $this->assertStringNotContainsString($listing, $this->get('/sitemaps/directory-1.xml')->streamedContent());
    }

    public function test_explicit_primary_changes_only_share_slug_and_preserves_all_subject_listings(): void
    {
        $teacher = $this->teacher(name: 'Sahib', subjects: ['Maths', 'English', 'Physics', 'Chemistry', 'Hindi']);
        $before = DB::table('teacher_profiles')->where('user_id', $teacher->user_id)->first();
        $pages = DB::table('seo_directory_pages')->orderBy('id')->get()->toJson();
        DB::transaction(function () use ($teacher): void {
            app(TeacherPrimarySubject::class)->save($teacher->user_id, ['primarySubjectId' => $this->subjects['Maths']]);
            app(TeacherPublicPages::class)->publish($teacher->user_id, $teacher->user_id);
        });
        $after = DB::table('teacher_profiles')->where('user_id', $teacher->user_id)->first();
        $this->assertSame($before->public_page_slug, $after->public_page_slug);
        $this->assertSame($before->seo_state_hash, $after->seo_state_hash);
        $this->assertSame('sahib-maths-kanpur', $after->subject_profile_slug);
        $this->assertSame($pages, DB::table('seo_directory_pages')->orderBy('id')->get()->toJson());
        $this->assertCount(5, TeacherPublicPages::subjects($teacher->user_id));
        $this->get('/teacher/'.$before->subject_profile_slug)->assertStatus(301)->assertRedirect('http://localhost/teacher/sahib-maths-kanpur');
        $this->get('/teacher/sahib-maths-kanpur')->assertOk()->assertSee('rel="canonical" href="http://localhost/teacher/'.$before->public_page_slug.'"', false);
    }

    public function test_existing_teacher_urls_and_my_webpage_links_redirect_after_subject_url_migration(): void
    {
        $teacher = $this->teacher(name: 'Sahib', subjects: ['Maths', 'English']);
        DB::table('teacher_profiles')->where('user_id', $teacher->user_id)->update(['public_page_slug' => 'sahib-kanpur', 'seo_state_hash' => null]);
        DB::transaction(fn () => SeoDirectory::claim('/teacher/sahib-kanpur', 'teacher', $teacher->user_id));
        DB::transaction(fn () => app(TeacherPublicPages::class)->publish($teacher->user_id));
        $saved = DB::table('teacher_profiles')->where('user_id', $teacher->user_id)->first();
        $this->assertSame('sahib-kanpur', $saved->public_page_slug);
        $this->assertSame('sahib-english-kanpur', $saved->subject_profile_slug);
        $url = 'http://localhost/teacher/sahib-english-kanpur';
        $this->get('/my-webpage/teacher/sahib-kanpur')->assertNotFound();
        $this->get('/teacher/sahib-kanpur')->assertOk()->assertSee('Sahib');
        $this->get($url)->assertOk()->assertSee('Sahib')->assertSee('English')->assertSee('Maths')
            ->assertSee('<link rel="canonical" href="http://localhost/teacher/sahib-kanpur">', false)
            ->assertSee('500.00')->assertSee('Patient teacher')->assertSee('PRIVATE HOUSE 99')->assertSee('View LinkedIn');
        $this->assertSame($url, TeacherPublicPages::urls($saved)['myWebpageUrl']);
        $before = DB::table('business_activity')->where('event', 'teacher.seo_state_changed')->where('entity_id', $teacher->user_id)->count();
        DB::transaction(fn () => app(TeacherPublicPages::class)->publish($teacher->user_id));
        $this->assertSame($before, DB::table('business_activity')->where('event', 'teacher.seo_state_changed')->where('entity_id', $teacher->user_id)->count());
    }

    public function test_subject_url_history_failure_rolls_back_new_slug_and_redirect_ownership(): void
    {
        $teacher = $this->teacher(name: 'Sahib');
        $before = $teacher->public_page_slug;
        DB::table('users')->where('id', $teacher->user_id)->update(['full_name' => 'Updated Sahib']);
        DB::listen(function ($query): void {
            if (str_contains($query->sql, 'insert into `business_activity`') && in_array('teacher.seo_state_changed', $query->bindings, true)) {
                throw new \RuntimeException('History unavailable');
            }
        });
        try {
            DB::transaction(fn () => app(TeacherPublicPages::class)->publish($teacher->user_id));
            $this->fail('History failure must roll back slug changes.');
        } catch (\RuntimeException $error) {
            $this->assertSame('History unavailable', $error->getMessage());
        }
        $this->assertDatabaseHas('teacher_profiles', ['user_id' => $teacher->user_id, 'public_page_slug' => $before]);
        $this->assertDatabaseMissing('seo_urls', ['path' => '/teacher/updated-sahib-maths-kanpur']);
    }

    public function test_separate_share_migration_restores_an_seo_url_replaced_by_the_previous_implementation(): void
    {
        $teacher = $this->teacher(name: 'Sahib', subjects: ['English', 'Maths']);
        DB::table('teacher_profiles')->where('user_id', $teacher->user_id)->update(['public_page_slug' => 'sahib-english-kanpur', 'seo_state_hash' => null]);
        $migration = require database_path('migrations/2026_11_18_000006_separate_teacher_share_urls.php');
        $migration->up();
        $this->assertDatabaseHas('teacher_profiles', ['user_id' => $teacher->user_id,
            'public_page_slug' => 'sahib-kanpur', 'subject_profile_slug' => 'sahib-english-kanpur']);
        $this->get('/teacher/sahib-kanpur')->assertOk();
        $this->get('/teacher/sahib-english-kanpur')->assertOk();
        $this->get('/my-webpage/teacher/sahib-kanpur')->assertNotFound();
        $events = DB::table('business_activity')->count();
        $migration->up();
        $this->assertSame($events, DB::table('business_activity')->count());
    }

    public function test_seo_reports_show_record_id_url_and_open_page_without_location_ids(): void
    {
        $this->institute();
        foreach (['seo-pages', 'seo-location-pages'] as $report) {
            $this->withSession(['admin_authenticated' => true])->get('/admin/reports/'.$report)
                ->assertOk()->assertSee('<th>ID</th><th>URL</th><th>Action</th>', false)
                ->assertSee('Open page')
                ->assertDontSee('<th>COUNTRY ID</th>', false)
                ->assertDontSee('<th>STATE ID</th>', false)
                ->assertDontSee('<th>CITY ID</th>', false);
            $csv = $this->get('/admin/reports/'.$report.'?export=1')->assertOk()->streamedContent();
            $this->assertStringStartsWith("id,path\n", $csv);
        }
    }

    public function test_admin_seo_reports_hide_empty_pages_without_deleting_their_urls(): void
    {
        $teacher = $this->teacher();
        $listing = DB::table('seo_directory_pages')->where('country', 'in')->where('city', 'Kanpur')->first();
        $this->assertNotNull($listing);
        $path = $listing->path;
        $admin = $this->withSession(['admin_authenticated' => true]);
        $admin->get('/admin/reports/seo-pages?q='.urlencode($path))->assertOk()->assertSee($path);

        DB::table('users')->where('id', $teacher->user_id)->update(['suspended_at' => now()]);
        $this->assertDatabaseHas('seo_directory_pages', ['id' => $listing->id, 'path' => $path]);
        $admin->get('/admin/reports/seo-pages?q='.urlencode($path))->assertOk()->assertDontSee('href="http://localhost'.$path.'"', false);
        $csv = $admin->get('/admin/reports/seo-pages?q='.urlencode($path).'&export=1')->assertOk()->streamedContent();
        $this->assertStringNotContainsString($path, $csv);

        DB::table('users')->where('id', $teacher->user_id)->update(['suspended_at' => null]);
        $admin->get('/admin/reports/seo-pages?q='.urlencode($path))->assertOk()->assertSee('href="http://localhost'.$path.'"', false);
    }

    public function test_location_wording_changes_keep_aliases_and_disabling_removes_sitemap_entries(): void
    {
        $this->institute();
        $old = '/in/kanpur-nagar/bithoor/maths-tuition';
        $id = DB::table('seo_location_pages')->where('path', $old)->value('id');
        $route = DB::table('seo_subject_routes')->where('subject_id', $this->subjects['Maths'])
            ->where('country', 'in')->where('language', 'en')->first();
        $body = ['id' => $route->id, 'subject_id' => $route->subject_id, 'country' => 'in', 'language' => 'en',
            'display_name' => 'Mathematics', 'city_slug' => 'mathematics-tuition', 'online_slug' => 'mathematics-online', 'enabled' => true];
        $this->withSession(['admin_authenticated' => true])->post('/admin/seo/subjects', $body)->assertRedirect();
        $new = '/in/kanpur-nagar/bithoor/mathematics-tuition';
        $this->assertSame($id, DB::table('seo_location_pages')->where('path', $new)->value('id'));
        $this->get($old)->assertRedirect('http://localhost'.$new);
        $this->get($new)->assertOk()->assertSee('Mathematics');
        $this->get('/sitemaps/locations-1.xml')->assertOk();
        $this->post('/admin/seo/subjects', [...$body, 'enabled' => false])->assertRedirect();
        $this->get($new)->assertNotFound();
        $xml = $this->get('/sitemaps/locations-1.xml')->streamedContent();
        $this->assertStringNotContainsString('mathematics-tuition', $xml);
        $this->get('/admin/reports/seo-location-pages?q=mathematics-tuition')->assertOk()
            ->assertSee('http://localhost'.$new)->assertDontSee('href="http://localhost'.$new.'"', false);
        $csv = $this->get('/admin/reports/seo-location-pages?q=mathematics-tuition&export=1')->streamedContent();
        $this->assertStringContainsString($new, $csv);
    }

    public function test_repair_removes_legacy_online_pages_without_recreating_them(): void
    {
        $teacher = $this->teacher();
        $profileUrl = '/teacher/'.$teacher->public_page_slug;
        $online = '/in/online/maths-tuition';
        $route = DB::table('seo_subject_routes')->where('subject_id', $this->subjects['Maths'])->where('language', 'en')->first();
        $id = DB::table('seo_directory_pages')->insertGetId(['route_id' => $route->id,
            'subject_id' => $route->subject_id, 'country' => 'in', 'language' => 'en', 'kind' => 'online',
            'city_slug' => 'online', 'path' => $online, 'created_at' => now(), 'updated_at' => now()]);
        SeoDirectory::claim($online, 'listing', $id);
        DB::table('teacher_profiles')->where('user_id', $teacher->user_id)->update(['lesson_modes' => '["in_person"]']);
        $service = app(SeoMaintenance::class);
        $before = DB::table('business_activity')->count();
        $this->artisan('seo:repair')->assertSuccessful();
        $this->assertTrue(DB::table('seo_directory_pages')->where('path', $online)->exists());
        $this->assertSame($before, DB::table('business_activity')->count());
        $removed = $service->prune();
        $this->assertSame(1, $removed['listing']);
        $this->assertFalse(DB::table('seo_directory_pages')->where('path', $online)->exists());
        $this->assertTrue(DB::table('seo_urls')->where('path', $online)->exists());
        $this->assertTrue(DB::table('business_activity')->where('event', 'seo.page_pruned')->exists());
        $this->get($profileUrl)->assertOk();
        $this->get('/in/kanpur/maths-tuition')->assertOk();
        $this->get($online)->assertNotFound();
        $this->assertSame(['listing' => 0, 'location' => 0], $service->prune());
        DB::table('teacher_profiles')->where('user_id', $teacher->user_id)->update(['lesson_modes' => '["online"]']);
        app(TeacherPublicPages::class)->publish($teacher->user_id);
        $this->get($online)->assertNotFound();
        $this->assertFalse(DB::table('seo_directory_pages')->where('kind', 'online')->exists());
        $this->get('/in?page=999')->assertNotFound();
    }

    public function test_repair_normalizes_long_starter_wording_and_preserves_backup_and_redirects(): void
    {
        Storage::fake('local');
        $domain = DB::table('subjects')->where('id', $this->subjects['Maths'])->value('domain_id');
        $name = 'OET English Test for Healthcare Workers';
        $this->subjects[$name] = DB::table('subjects')->insertGetId(['domain_id' => $domain, 'name' => $name]);
        $teacher = $this->teacher(subjects: [$name]);
        $route = DB::table('seo_subject_routes')->where('subject_id', $this->subjects[$name])->first();
        $long = 'oet-english-test-for-healthcare-workers-tuition';
        DB::table('seo_subject_routes')->where('id', $route->id)->update(['city_slug' => $long, 'online_slug' => $long]);
        app(TeacherPublicPages::class)->publish($teacher->user_id);
        $old = '/in/kanpur/'.$long;
        $this->get($old)->assertOk();
        $this->artisan('seo:repair', ['--apply' => true])->assertSuccessful();
        $this->get($old)->assertRedirect('http://localhost/in/kanpur/oet-tuition');
        $this->get('/in/online/oet-tuition')->assertNotFound();
        $files = Storage::disk('local')->files('seo-backups');
        $this->assertCount(1, $files);
        $backup = json_decode(Storage::disk('local')->get($files[0]), true);
        $this->assertCount(1, $backup['seo_subject_routes']);
        $this->assertSame($long, $backup['seo_subject_routes'][0]['city_slug']);
        $events = DB::table('business_activity')->count();
        $this->artisan('seo:repair', ['--apply' => true])->assertSuccessful();
        $this->assertSame($events, DB::table('business_activity')->count());
        $owner = DB::table('seo_directory_pages')->where('path', '/in/kanpur/oet-tuition')->value('id');
        $this->assertFalse(SeoDirectory::claim($old, 'listing', $owner + 999999));
    }

    public function test_prune_aborts_without_deleting_when_history_fails(): void
    {
        $teacher = $this->teacher();
        DB::table('users')->where('id', $teacher->user_id)->update(['suspended_at' => now()]);
        $pages = DB::table('seo_directory_pages')->count();
        $this->app->instance(BusinessActivityRecorder::class, new class
        {
            public function record(...$arguments): never
            {
                throw new \RuntimeException('History unavailable');
            }
        });
        try {
            app(SeoMaintenance::class)->prune();
            $this->fail('Expected cleanup failure.');
        } catch (\RuntimeException $error) {
            $this->assertSame('History unavailable', $error->getMessage());
        }
        $this->assertSame($pages, DB::table('seo_directory_pages')->count());
    }

    public function test_cleanup_and_its_events_roll_back_together(): void
    {
        $teacher = $this->teacher();
        DB::table('users')->where('id', $teacher->user_id)->update(['suspended_at' => now()]);
        $pages = DB::table('seo_directory_pages')->count();
        $events = DB::table('business_activity')->count();
        DB::beginTransaction();
        app(SeoMaintenance::class)->prune();
        $this->assertSame(0, DB::table('seo_directory_pages')->count());
        DB::rollBack();
        $this->assertSame($pages, DB::table('seo_directory_pages')->count());
        $this->assertSame($events, DB::table('business_activity')->count());
    }

    public function test_country_slug_wording_and_native_page_language(): void
    {
        foreach ([['United Kingdom', 'London', '/gb/london/maths-tutor', 'en'],
            ['United States', 'Houston', '/us/houston/math-tutoring', 'en'],
            ['Spain', 'Madrid', '/es/madrid/clases-particulares-de-matematicas', 'es'],
            ['United Arab Emirates', 'Dubai', '/ae/dubai/maths-tutor', 'ar'],
            ['Japan', 'Tokyo', '/jp/tokyo/maths-tutor', 'ja'],
            ['Russia', 'Moscow', '/ru/moscow/maths-tutor', 'ru'],
            ['Bangladesh', 'Dhaka', '/bd/dhaka/maths-tuition', 'bn'],
            ['Pakistan', 'Lahore', '/pk/lahore/maths-tuition', 'ur'],
            ['China', 'Beijing', '/cn/beijing/maths-tutor', 'zh']] as [$country, $city, $path, $language]) {
            $teacher = $this->teacher('Teacher '.$city, $city, $country);
            $this->get($path)->assertOk()->assertSee('<html lang="'.$language.'"', false);
            $this->get('/teacher/'.$teacher->public_page_slug)->assertOk()->assertSee('<html lang="'.$language.'"', false);
        }
        $this->get('/ae/dubai/maths-tutor')->assertOk()->assertSee('dir="rtl"', false);
    }

    public function test_online_subject_urls_are_not_generated_or_public(): void
    {
        $this->teacher('India Online', subjects: ['IELTS']);
        $this->teacher('India Offline', subjects: ['IELTS'], modes: ['in_person']);
        $this->teacher('USA Online', 'Houston', 'United States', ['IELTS']);
        $this->get('/in/online/ielts-coaching')->assertNotFound();
        $this->get('/in/hi/online/ielts-coaching')->assertNotFound();
        $this->assertFalse(DB::table('seo_directory_pages')->where('kind', 'online')->exists());
        $xml = $this->get('/sitemaps/directory-1.xml')->streamedContent();
        $this->assertStringNotContainsString('/online/', $xml);
        $this->get('/us/online/ielts-prep')->assertNotFound();
        $this->get('/in/kanpur/ielts-tuition')->assertOk()->assertSee('India Offline');
    }

    public function test_duplicate_names_and_edits_keep_url_ownership_and_aliases(): void
    {
        $first = $this->teacher();
        $second = $this->teacher();
        $this->assertSame('asha-sharma-kanpur', $first->public_page_slug);
        $this->assertSame('asha-sharma-kanpur-'.$second->user_id, $second->public_page_slug);
        DB::table('users')->where('id', $first->user_id)->update(['full_name' => 'Asha Verma']);
        DB::table('teacher_profiles')->where('user_id', $first->user_id)->update(['city' => 'Delhi']);
        app(TeacherPublicPages::class)->publish($first->user_id, $first->user_id);
        $this->get('/teacher/asha-sharma-kanpur')->assertStatus(301)->assertRedirect('http://localhost/teacher/asha-verma-delhi');
        $this->get('/in/delhi/maths-tuition')->assertOk()->assertSee('Asha Verma');
        $this->get('/in/kanpur/maths-tuition')->assertOk()->assertDontSee('Asha Verma');
    }

    public function test_missing_country_and_ineligible_teachers_do_not_publish_empty_pages(): void
    {
        $missing = $this->teacher(country: null);
        $this->assertNull(TeacherPublicPages::urls($missing)['teacherSeoUrl']);
        $valid = $this->teacher();
        DB::table('users')->where('id', $valid->user_id)->update(['suspended_at' => now()]);
        $this->get('/teacher/'.$valid->public_page_slug)->assertNotFound();
        $this->get('/in/kanpur/maths-tuition')->assertNotFound();
        $this->get('/in/online/maths-tuition')->assertNotFound();
        $xml = $this->get('/sitemap.xml')->assertOk()->streamedContent();
        $this->assertStringNotContainsString('/sitemaps/teachers-', $xml);
    }

    public function test_explicit_country_edit_overrides_an_old_country_code(): void
    {
        $teacher = $this->teacher();
        DB::table('teacher_profiles')->where('user_id', $teacher->user_id)->update(['country_code' => 'IN', 'country' => 'Spain']);
        app(TeacherPublicPages::class)->publish($teacher->user_id);
        $this->assertSame('es', DB::table('teacher_profiles')->where('user_id', $teacher->user_id)->value('seo_country'));
        $this->get('/in/kanpur/maths-tuition')->assertNotFound();
        $this->get('/es/kanpur/clases-particulares-de-matematicas')->assertOk()->assertSee('<html lang="es"', false);
    }

    public function test_untranslated_subjects_wait_for_admin_localized_wording(): void
    {
        $domain = DB::table('subjects')->where('id', $this->subjects['Maths'])->value('domain_id');
        $this->subjects['Guitar'] = DB::table('subjects')->insertGetId(['domain_id' => $domain, 'name' => 'Guitar']);
        $this->teacher(subjects: ['Guitar']);
        $this->get('/in/kanpur/guitar-tuition')->assertNotFound();
        $this->withSession(['admin_authenticated' => true])->post('/admin/seo/subjects', [
            'subject_id' => $this->subjects['Guitar'], 'country' => 'in', 'language' => 'en',
            'display_name' => 'Guitar', 'city_slug' => 'guitar-tuition', 'online_slug' => 'guitar-tuition', 'enabled' => true,
        ])->assertRedirect();
        $this->get('/in/kanpur/guitar-tuition')->assertOk();
        $this->get('/in/hi/kanpur/guitar-tuition')->assertNotFound();
        $this->withSession(['admin_authenticated' => true])->post('/admin/seo/subjects', [
            'subject_id' => $this->subjects['Guitar'], 'country' => 'in', 'language' => 'hi',
            'display_name' => 'गिटार', 'city_slug' => 'guitar-tuition', 'online_slug' => 'guitar-tuition', 'enabled' => true,
        ])->assertRedirect();
        $this->get('/in/hi/kanpur/guitar-tuition')->assertStatus(301)
            ->assertRedirect('http://localhost/in/kanpur/guitar-tuition?lang=hi');
        $this->get('/in/kanpur/guitar-tuition?lang=hi')->assertOk()->assertSee('गिटार');
    }

    public function test_admin_mapping_edits_redirect_old_listing_paths_and_export_logged_reports(): void
    {
        $this->teacher();
        $this->get('/admin/seo/subjects')->assertRedirect('/admin/login');
        $this->post('/admin/seo/sync')->assertRedirect('/admin/login');
        $route = DB::table('seo_subject_routes')->where('country', 'in')->where('language', 'en')->first();
        $body = ['id' => $route->id, 'subject_id' => $route->subject_id, 'country' => 'in', 'language' => 'en',
            'display_name' => 'Mathematics', 'city_slug' => 'mathematics-tuition', 'online_slug' => 'maths-tuition', 'enabled' => true];
        $this->withSession(['admin_authenticated' => true])->post('/admin/seo/subjects', $body)->assertRedirect();
        $this->get('/in/kanpur/maths-tuition')->assertStatus(301)->assertRedirect('http://localhost/in/kanpur/mathematics-tuition');
        $this->get('/in/kanpur/mathematics-tuition')->assertOk()->assertSee('Mathematics');
        $this->post('/admin/seo/subjects', [
            'subject_id' => $this->subjects['English'], 'country' => 'in', 'language' => 'en',
            'display_name' => 'English', 'city_slug' => 'maths-tuition', 'online_slug' => 'english-tuition', 'enabled' => true,
        ])->assertSessionHasErrors('city_slug');
        $this->get('/admin/reports/seo-pages?q=mathematics-tuition')->assertOk()->assertSee('Open page')->assertSee('Published');
        $csv = $this->get('/admin/reports/seo-pages?q=mathematics-tuition&export=1')->assertOk()->streamedContent();
        $this->assertStringContainsString('/in/kanpur/mathematics-tuition', $csv);
        $this->assertStringContainsString('eligible_providers', $csv);
        $this->assertGreaterThanOrEqual(3, DB::table('admin_report_access_log')->count());
        $this->post('/admin/seo/subjects', [...$body, 'enabled' => false])->assertRedirect();
        $this->get('/in/kanpur/mathematics-tuition')->assertNotFound();
        $this->get('/admin/reports/seo-pages?q=mathematics-tuition')->assertOk()->assertSee('Disabled');
    }

    public function test_listing_pagination_and_streamed_sitemaps_use_new_canonical_urls(): void
    {
        foreach (range(1, 21) as $index) {
            $this->teacher('Teacher '.$index, modes: ['in_person']);
        }
        $this->get('/in/kanpur/maths-tuition?page=2')->assertOk()
            ->assertSee('<link rel="canonical" href="http://localhost/in/kanpur/maths-tuition?page=2">', false);
        $this->get('/in/kanpur/maths-tuition?page=999')->assertNotFound();
        $index = $this->get('/sitemap.xml')->assertOk()->streamedContent();
        $this->assertStringContainsString('/sitemaps/teachers-1.xml', $index);
        $xml = $this->get('/sitemaps/directory-1.xml')->assertOk()->streamedContent();
        $this->assertStringNotContainsString('hreflang=', $xml);
        $this->assertStringNotContainsString('/in/hi/', $xml);
        $this->assertStringContainsString('/in/kanpur/maths-tuition', $xml);
        $this->assertStringNotContainsString('/teachers/', $xml);
        $this->get('/sitemaps/directory-999.xml')->assertNotFound();
    }

    public function test_publication_rolls_back_source_state_url_registry_and_history_together(): void
    {
        $teacher = $this->teacher();
        $this->app->instance(BusinessActivityRecorder::class, new class
        {
            public function record(...$arguments): never
            {
                throw new \RuntimeException('History unavailable');
            }
        });
        try {
            DB::transaction(function () use ($teacher): void {
                DB::table('teacher_profiles')->where('user_id', $teacher->user_id)->update(['city' => 'Delhi']);
                app(TeacherPublicPages::class)->publish($teacher->user_id);
            });
            $this->fail('Expected publication failure.');
        } catch (\RuntimeException $error) {
            $this->assertSame('History unavailable', $error->getMessage());
        }
        $this->assertSame('Kanpur', DB::table('teacher_profiles')->where('user_id', $teacher->user_id)->value('city'));
        $this->assertFalse(DB::table('seo_urls')->where('path', '/teacher/asha-sharma-delhi')->exists());
    }
}
