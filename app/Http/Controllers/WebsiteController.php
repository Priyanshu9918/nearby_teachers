<?php

namespace App\Http\Controllers;

use App\Reporting\BusinessActivityRecorder;
use App\Services\LocationIdentity;
use App\Services\SeoDirectory;
use App\Support\PublicLanguages;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class WebsiteController extends Controller
{
    public function home(Request $request): Response
    {
        if (in_array($request->getHost(), ['teachers.britishschooloflanguages.com', parse_url(config('seo.public_url'), PHP_URL_HOST)], true)) {
            return response()->view('seo.site-home', [
                'lang' => 'en', 't' => PublicLanguages::translations('en'),
            ]);
        }

        return $this->renderWebsite($request, 'site.home');
    }

    public function privacyPolicy(Request $request): Response
    {
        return $this->renderWebsite($request, 'site.privacy-policy');
    }

    public function locationLookup(Request $request): Response
    {
        return $this->renderWebsite($request, 'site.location-lookup');
    }

    public function directory(Request $request): Response
    {
        $teacherCities = DB::table('teacher_profiles')
            ->join('users as teacher_user', 'teacher_user.id', '=', 'teacher_profiles.user_id')
            ->whereNull('teacher_user.deactivated_at')
            ->whereNotNull('teacher_profiles.city')
            ->whereNotNull('teacher_profiles.slug')
            ->select('teacher_profiles.city as city')
            ->selectRaw('count(*) as listing_count')
            ->groupBy('teacher_profiles.city');
        $instituteCities = DB::table('institute_profiles')
            ->join('users as institute_user', 'institute_user.id', '=', 'institute_profiles.user_id')
            ->whereNull('institute_user.deactivated_at')
            ->where('is_profile_complete', true)
            ->whereNotNull('institute_profiles.city')
            ->whereNotNull('institute_profiles.slug')
            ->select('institute_profiles.city as city')
            ->selectRaw('count(*) as listing_count')
            ->groupBy('institute_profiles.city');
        $cities = DB::query()
            ->fromSub($teacherCities->unionAll($instituteCities), 'city_counts')
            ->select('city')
            ->selectRaw('sum(listing_count) as listing_count')
            ->groupBy('city')
            ->orderByDesc('listing_count')
            ->orderBy('city')
            ->get();

        $this->logPageView($request, 'city_directory');

        return $this->renderWebsite($request, 'site.directory', ['cities' => $cities]);
    }

    public function institute(Request $request, string $slug): Response
    {
        $institute = DB::table('institute_profiles as p')
            ->join('users as u', 'u.id', '=', 'p.user_id')
            ->whereNull('u.deactivated_at')
            ->where('p.slug', $slug)
            ->where('p.is_profile_complete', true)
            ->select('p.*')
            ->selectRaw("COALESCE(NULLIF(p.listing_name, ''), u.full_name) AS full_name")
            ->selectRaw("CASE WHEN u.avatar_status = 'approved' THEN u.avatar_url ELSE NULL END AS avatar_url")
            ->selectSub(
                DB::table('bookings')
                    ->selectRaw('count(*)')
                    ->whereColumn('provider_id', 'p.user_id')
                    ->where('status', 'completed'),
                'lessons_completed'
            )
            ->first();

        if ($institute === null) {
            return $this->renderWebsite($request, 'site.not-found', ['message' => 'This institute page could not be found.'], 404);
        }

        $subjects = DB::table('profile_subjects as ps')
            ->join('subjects as s', 's.id', '=', 'ps.subject_id')
            ->where('ps.profile_type', 'institute')
            ->where('ps.profile_id', $institute->user_id)
            ->select('s.name')
            ->orderBy('s.name')
            ->get();

        $this->logPageView($request, 'institute', $slug);

        return $this->renderWebsite($request, 'site.provider', [
            'provider' => $institute,
            'providerType' => 'institute',
            'subjects' => $subjects,
            'downloadHref' => route('download', ['type' => 'institute', 'slug' => $institute->slug]),
        ]);
    }

    private function publicTeachers(): Builder
    {
        return app(SeoDirectory::class)->teachers();
    }

    public function city(Request $request, string $city): Response
    {
        $location = app(LocationIdentity::class)->normalize($request->validate(LocationIdentity::rules()));
        $cityId = $location['cityId'] ?? null;
        $teachers = $this->publicTeachers()
            ->when($cityId !== null, fn ($query) => $query->where('p.city_id', $cityId), fn ($query) => $query->whereRaw('lower(p.city) = lower(?)', [$city]))
            ->whereNotNull('p.slug')
            ->selectRaw('p.public_page_slug AS slug')->addSelect('p.rating_avg', 'p.rating_count')
            ->addSelect('u.referral_points')
            ->selectRaw('COALESCE(NULLIF(p.listing_name, \'\'), u.full_name) AS full_name')
            ->orderByDesc('u.referral_points')->orderByDesc('p.rating_avg')
            ->get();
        $institutes = DB::table('institute_profiles as p')
            ->where('p.is_profile_complete', true)
            ->join('users as u', 'u.id', '=', 'p.user_id')
            ->whereNull('u.deactivated_at')
            ->when($cityId !== null, fn ($query) => $query->where('p.city_id', $cityId), fn ($query) => $query->whereRaw('lower(p.city) = lower(?)', [$city]))
            ->whereNotNull('p.slug')
            ->select('p.slug', 'p.rating_avg', 'p.rating_count', 'p.is_bsl_official', 'u.referral_points')
            ->selectRaw("COALESCE(NULLIF(p.listing_name, ''), u.full_name) AS full_name")
            ->orderByDesc('u.referral_points')->orderByDesc('p.is_bsl_official')
            ->orderByDesc('p.rating_avg')
            ->get();
        $subjects = DB::table('profile_subjects as ps')
            ->join('subjects as s', 's.id', '=', 'ps.subject_id')
            ->leftJoin('teacher_profiles as tp', function ($join): void {
                $join->on('tp.user_id', '=', 'ps.profile_id')->where('ps.profile_type', '=', 'teacher');
            })
            ->leftJoin('institute_profiles as ip', function ($join): void {
                $join->on('ip.user_id', '=', 'ps.profile_id')->where('ps.profile_type', '=', 'institute')->where('ip.is_profile_complete', true);
            })
            ->whereExists(function ($query): void {
                $query->selectRaw('1')->from('users as listing_user')
                    ->whereColumn('listing_user.id', 'ps.profile_id')->whereNull('listing_user.deactivated_at');
            })
            ->where(function ($query) use ($city, $cityId): void {
                if ($cityId !== null) {
                    $query->where('tp.city_id', $cityId)->orWhere('ip.city_id', $cityId);

                    return;
                }
                $query->whereRaw('lower(tp.city) = lower(?)', [$city])
                    ->orWhereRaw('lower(ip.city) = lower(?)', [$city]);
            })
            ->select('s.name')
            ->distinct()
            ->orderBy('s.name')
            ->get();

        $this->logPageView($request, 'city_index', $city);

        return $this->renderWebsite($request, 'site.city', [
            'city' => $city,
            'teachers' => $teachers,
            'institutes' => $institutes,
            'subjects' => $subjects,
        ]);
    }

    public function feed(Request $request, string $city): Response
    {
        $posts = DB::table('posts as p')
            ->join('users as u', 'u.id', '=', 'p.author_id')
            ->whereRaw('lower(p.city) = lower(?)', [$city])
            ->select('p.*', 'u.full_name as author_name')
            ->selectSub(DB::table('post_likes')->selectRaw('count(*)')->whereColumn('post_id', 'p.id'), 'like_count')
            ->selectSub(DB::table('post_comments')->selectRaw('count(*)')->whereColumn('post_id', 'p.id'), 'comment_count')
            ->orderByDesc('p.created_at')
            ->limit(50)
            ->get();

        $this->logPageView($request, 'city_feed', $city);

        return $this->renderWebsite($request, 'site.feed', [
            'city' => $city,
            'posts' => $posts,
            'downloadHref' => route('download', ['type' => 'feed', 'slug' => $city]),
        ]);
    }

    public function download(Request $request): RedirectResponse|Response
    {
        $type = $request->query('type');
        $slug = $request->query('slug');
        $referral = $request->query('ref');
        $platform = $this->detectPlatform((string) $request->userAgent());
        $target = is_string($type) && is_string($slug) ? $type.':'.$slug : null;
        $this->logPageView($request, 'download', $target, $platform);
        $visitorToken = $this->trackReferralClick($request, $referral);
        $referralLinkOpened = is_string($referral) && $referral !== '';

        $deepLinkPath = is_string($type) && is_string($slug)
            ? '/'.rawurlencode($type).'/'.rawurlencode($slug)
            : '/';
        $referrer = 'deep_link_path='.$deepLinkPath;
        if ($visitorToken !== null && is_string($referral) && $referral !== '') {
            $referrer .= '&ref='.rawurlencode($referral);
        }

        $androidUrl = config('services.nearby_teacher.android_play_store_url');
        $iosUrl = config('services.nearby_teacher.ios_app_store_url');
        $androidReferralUrl = filled($androidUrl)
            ? $this->appendQueryParameter($androidUrl, 'referrer', $referrer)
            : null;

        if ($referralLinkOpened) {
            $response = $this->renderReferralPage($request, [
                'ref' => $referral,
                'referralValid' => $visitorToken !== null,
                'androidUrl' => $androidReferralUrl,
                'iosUrl' => $iosUrl,
            ]);

            return $this->attachReferralCookie($response, $visitorToken, $request);
        }

        if ($platform === 'android' && filled($androidUrl)) {
            return $this->attachReferralCookie(
                redirect()->away($androidReferralUrl),
                $visitorToken,
                $request,
            );
        }
        if ($platform === 'ios' && filled($iosUrl)) {
            return $this->attachReferralCookie(redirect()->away($iosUrl), $visitorToken, $request);
        }

        $response = $this->renderWebsite($request, 'site.download', [
            'iosUrl' => $iosUrl,
            'androidUrl' => $androidUrl,
            'deepLinkPath' => $deepLinkPath,
            'ref' => is_string($referral) ? $referral : null,
        ]);

        return $this->attachReferralCookie($response, $visitorToken, $request);
    }

    public function trackReferralClick(Request $request, mixed $referral): ?string
    {
        if (! is_string($referral) || $referral === '' || strlen($referral) > 32) {
            return null;
        }

        $referrerId = DB::table('users')->where('referral_code', $referral)->value('id');
        if ($referrerId === null) {
            return null;
        }

        $visitorToken = $request->cookie('nt_referral_visitor');
        if (! is_string($visitorToken) || preg_match('/^[a-f0-9]{64}$/D', $visitorToken) !== 1) {
            $visitorToken = bin2hex(random_bytes(32));
        }

        $visitorHash = hash('sha256', $visitorToken);
        DB::transaction(function () use ($referrerId, $visitorHash): void {
            if (DB::table('users')->where('id', $referrerId)->lockForUpdate()->first(['id']) === null) {
                return;
            }

            try {
                $clickId = DB::table('referral_clicks')->insertGetId([
                    'referrer_id' => $referrerId,
                    'visitor_hash' => $visitorHash,
                    'created_at' => now(),
                ]);
            } catch (QueryException $exception) {
                if ($this->isUniqueConstraintViolation($exception)) {
                    return;
                }

                throw $exception;
            }

            app(BusinessActivityRecorder::class)->record('referral.clicked', $clickId, null,
                $referrerId, after: ['point_delta' => 0]);
        }, 3);

        return $visitorToken;
    }

    private function attachReferralCookie(RedirectResponse|Response $response, ?string $visitorToken, Request $request): RedirectResponse|Response
    {
        if ($visitorToken !== null) {
            $response->headers->setCookie(cookie('nt_referral_visitor', $visitorToken, 60 * 24 * 365,
                '/', null, $request->isSecure(), true, false, 'lax'));
        }

        return $response;
    }

    private function isUniqueConstraintViolation(QueryException $exception): bool
    {
        $sqlState = $exception->errorInfo[0] ?? '';
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);

        return $sqlState === '23000' && $driverCode === 1062;
    }

    private function viewData(Request $request): array
    {
        $lang = $this->language($request);
        $path = base_path('src/i18n/'.$lang.'.json');
        $json = file_get_contents($path);
        if ($json === false) {
            throw new \RuntimeException('Unable to read the website translation catalogue.');
        }

        return [
            'lang' => $lang,
            't' => json_decode($json, true, 512, JSON_THROW_ON_ERROR),
            'languages' => $this->languages(),
        ];
    }

    private function renderWebsite(Request $request, string $view, array $data = [], int $status = 200): Response
    {
        return response()->view($view, $data + $this->viewData($request), $status);
    }

    public function renderReferralPage(Request $request, array $data = []): Response
    {
        return $this->renderWebsite($request, 'site.referral', $data + [
            'lang' => 'en',
            't' => PublicLanguages::translations('en'),
        ]);
    }

    private function language(Request $request): string
    {
        return PublicLanguages::resolve($request);
    }

    private function languages(): array
    {
        return PublicLanguages::all();
    }

    private function logPageView(Request $request, string $pageType, ?string $target = null, ?string $platform = null): void
    {
        try {
            DB::table('page_views')->insert([
                'page_type' => $pageType,
                'target' => $target,
                'platform' => $platform,
                'referrer' => $request->header('referer'),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 2048),
                'created_at' => now(),
            ]);
        } catch (Throwable $exception) {
            Log::error('Website page-view logging failed.', ['exception' => $exception::class]);
        }
    }

    private function detectPlatform(string $userAgent): string
    {
        $userAgent = strtolower($userAgent);
        if (preg_match('/iphone|ipad|ipod/', $userAgent) === 1) {
            return 'ios';
        }
        if (str_contains($userAgent, 'android')) {
            return 'android';
        }
        if (str_contains($userAgent, 'mobile')) {
            return 'unknown';
        }

        return 'desktop';
    }

    private function appendQueryParameter(string $url, string $key, string $value): string
    {
        $fragment = '';
        if (($fragmentPosition = strpos($url, '#')) !== false) {
            $fragment = substr($url, $fragmentPosition);
            $url = substr($url, 0, $fragmentPosition);
        }
        $separator = str_contains($url, '?') ? '&' : '?';

        return $url.$separator.rawurlencode($key).'='.rawurlencode($value).$fragment;
    }
}
