<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Reporting\SearchAnalyticsRecorder;
use App\Services\LocationIdentity;
use App\Services\Presence\UserPresence;
use App\Support\GeoBounds;
use App\Support\PublicLanguages;
use App\Support\ReferralRating;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SearchController extends Controller
{
    private const MIN_VOTES = 5;

    private const PRIOR_RATING = 4.0;

    public function filter(Request $request): JsonResponse
    {
        $locationIds = array_filter($request->validate(LocationIdentity::rules()), static fn ($id) => $id !== null);
        $request->merge(app(LocationIdentity::class)->normalize($locationIds));
        $bsl = $this->isBslSubject($request->validate(['subjectId' => ['sometimes', 'integer', 'exists:subjects,id']])['subjectId'] ?? null);
        $data = $request->validate([
            'mode' => ['required', 'in:nearby,other-city,online'],
            'lat' => [$bsl ? 'sometimes' : 'required_with:lng,radiusKm', 'numeric', 'between:-90,90'],
            'lng' => [$bsl ? 'sometimes' : 'required_with:lat,radiusKm', 'numeric', 'between:-180,180'],
            'radiusKm' => ['sometimes', 'numeric', 'gt:0', 'max:500'],
            'city' => ['sometimes', 'required', 'string', 'max:160'],
            'country' => ['sometimes', 'required', 'string', 'max:160'],
            'subjectId' => ['sometimes', 'integer', 'exists:subjects,id'],
            'q' => ['sometimes', 'string', 'max:200'],
            'minPrice' => ['sometimes', 'numeric', 'min:0', 'max:99999999.99'],
            'maxPrice' => ['sometimes', 'numeric', 'min:0', 'max:99999999.99', ...($request->has('minPrice') ? ['gte:minPrice'] : [])],
            'currency' => ['sometimes', 'string', 'size:3', 'regex:/^[A-Za-z]{3}$/'],
            'lessonMode' => ['sometimes', 'in:online,in_person,home_tuition'],
            'trialDays' => ['sometimes', 'integer', 'between:0,7'],
            'freeOnly' => ['sometimes', 'in:true,false'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:10000'],
            'perPage' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);
        if (! $bsl && $data['mode'] === 'other-city' && ! isset($data['city']) && ! isset($data['country'])) {
            throw ValidationException::withMessages(['city' => 'Provide a city or country for other-city search.']);
        }
        if ($data['mode'] === 'online' && isset($data['lessonMode']) && $data['lessonMode'] !== 'online') {
            throw ValidationException::withMessages(['lessonMode' => 'Online search requires online lessons.']);
        }
        if (($data['freeOnly'] ?? 'false') === 'true' && ($data['minPrice'] ?? 0) > 0) {
            throw ValidationException::withMessages(['minPrice' => 'A positive minimum price cannot be combined with freeOnly.']);
        }
        $currency = strtoupper($data['currency'] ?? 'INR');
        $currencyFiltered = isset($data['minPrice']) || isset($data['maxPrice'])
            || ($data['freeOnly'] ?? 'false') === 'true' || isset($data['currency']);
        $branches = [];
        foreach (['teacher' => 'rate_per_hour', 'institute' => 'starting_rate'] as $type => $price) {
            $query = DB::table($type.'_profiles as p')->join('users as u', 'u.id', '=', 'p.user_id')
                ->where('u.account_type', $type)->whereNull('u.suspended_at')->whereNull('u.deactivated_at')
                ->whereNotNull('u.phone_verified_at')->whereNotNull('u.profile_completed_at')
                ->where('p.is_profile_complete', true)
                ->selectRaw('? AS profile_type', [$type])
                ->addSelect('p.user_id', 'u.full_name', 'u.referral_points', 'p.city', 'p.state', 'p.country',
                    'p.currency', 'p.lesson_modes', 'p.trial_days', 'p.rating_avg', 'p.rating_count', 'p.is_verified')
                ->selectRaw('p.'.$price.' AS price')
                ->selectRaw("CASE WHEN u.avatar_status = 'approved' THEN u.avatar_url ELSE NULL END AS avatar_url");
            if ($bsl) {
                $type === 'institute' ? $query->where('p.is_bsl', true) : $query->whereRaw('1 = 0');
            } elseif (isset($data['subjectId'])) {
                $query->whereExists(function ($subjects) use ($type, $data): void {
                    $subjects->selectRaw('1')->from('profile_subjects as ps')
                        ->whereColumn('ps.profile_id', 'p.user_id')->where('ps.profile_type', $type)
                        ->where('ps.subject_id', $data['subjectId']);
                });
            }
            if (isset($data['lat'], $data['lng'])) {
                $longitude = (float) $data['lng'] === -180.0 ? 180.0 : (float) $data['lng'];
                $distance = 'CASE WHEN p.latitude BETWEEN -90 AND 90 AND p.longitude BETWEEN -180 AND 180 THEN ST_Distance_Sphere(POINT(IF(p.longitude = -180, 180, p.longitude), p.latitude), POINT(?, ?)) END';
                $query->selectRaw($distance.' / 1000 AS distance_km', [$longitude, (float) $data['lat']]);
                // Coordinates provide ordering; only an explicit radius limits inclusion.
                if (isset($data['radiusKm']) && ! $bsl) {
                    $radius = (float) $data['radiusKm'] * 1000;
                    [$bounds, $bindings] = GeoBounds::sql((float) $data['lat'], $longitude, $radius, 'p');
                    $query->whereRaw($bounds, $bindings)
                        ->whereRaw($distance.' <= ?', [$longitude, (float) $data['lat'], $radius]);
                }
            } else {
                $query->selectRaw('NULL AS distance_km');
            }
            if (! $bsl) {
                foreach (LocationIdentity::TABLES as $location => $_) {
                    if (isset($locationIds[$location.'Id']) || $request->filled($location.'Id')) {
                        $query->where('p.'.($location === 'subDistrict' ? 'sub_district' : $location).'_id', (int) $request->input($location.'Id'));

                        continue;
                    }
                    if (! in_array($location, ['city', 'country'], true)) {
                        continue;
                    }
                    if (isset($data[$location])) {
                        $query->whereRaw('LOWER(p.'.$location.') = LOWER(?)', [trim($data[$location])]);
                    }
                }
            }
            if (isset($data['q']) && trim($data['q']) !== '') {
                $query->where(function ($names) use ($data): void {
                    $names->where('u.full_name', 'like', '%'.$data['q'].'%')
                        ->orWhere('p.listing_name', 'like', '%'.$data['q'].'%');
                });
            }
            if ($currencyFiltered) {
                $query->where('p.currency', $currency);
            }
            if (isset($data['minPrice'])) {
                $query->where('p.'.$price, '>=', $data['minPrice']);
            }
            if (isset($data['maxPrice'])) {
                $query->where('p.'.$price, '<=', $data['maxPrice']);
            }
            if (($data['freeOnly'] ?? 'false') === 'true') {
                $query->where('p.'.$price, 0);
            }
            $lessonMode = $data['mode'] === 'online' ? 'online' : ($data['lessonMode'] ?? null);
            if ($lessonMode !== null) {
                $query->whereJsonContains('p.lesson_modes', $lessonMode);
            }
            if (isset($data['trialDays'])) {
                $query->where('p.trial_days', $data['trialDays']);
            }
            $branches[] = $query;
        }
        // Count only matching rows, without projecting/sorting response fields or distances.
        $countBranches = array_map(static fn ($branch) => (clone $branch)->select([])->selectRaw('COUNT(*) AS aggregate'), $branches);
        $total = (int) DB::query()->fromSub($countBranches[0]->unionAll($countBranches[1]), 'provider_counts')->sum('aggregate');
        $query = DB::query()->fromSub($branches[0]->unionAll($branches[1]), 'providers');
        $page = (int) ($data['page'] ?? 1);
        $perPage = (int) ($data['perPage'] ?? 20);
        $query->orderByDesc('referral_points');
        if (isset($data['lat'], $data['lng'])) {
            $query->orderByRaw('distance_km IS NULL')->orderBy('distance_km');
        }
        $rows = $query
            ->orderBy('profile_type')->orderBy('user_id')->offset(($page - 1) * $perPage)->limit($perPage)->get();
        foreach ($rows as $row) {
            $row->price = $row->price === null ? null : (float) $row->price;
            $row->distance_km = $row->distance_km === null ? null : (float) $row->distance_km;
            $row->lesson_modes = json_decode($row->lesson_modes ?: '[]', true, flags: JSON_THROW_ON_ERROR);
            $row->trial_days = (int) $row->trial_days;
        }
        app(SearchAnalyticsRecorder::class)->record('filtered', $data['mode'], $data['city'] ?? $data['country'] ?? null,
            isset($data['subjectId']) ? (int) $data['subjectId'] : null, $total,
            isset($data['lat']) ? (float) $data['lat'] : null,
            isset($data['lng']) ? (float) $data['lng'] : null,
            isset($data['radiusKm']) ? (float) $data['radiusKm'] : null,
            ($data['freeOnly'] ?? 'false') === 'true',
            filters: ['min_price' => $data['minPrice'] ?? null, 'max_price' => $data['maxPrice'] ?? null,
                'currency' => $currencyFiltered ? $currency : null, 'lesson_mode' => $lessonMode, 'trial_days' => $data['trialDays'] ?? null], locationIds: LocationIdentity::columns($locationIds));

        return $this->providerResponse(['mode' => $data['mode'], 'totalCount' => $total,
            'page' => $page, 'perPage' => $perPage, 'results' => $rows], includeSubjects: true);
    }

    public function dashboard(Request $request): JsonResponse
    {
        $bsl = $this->isBslSubject($request->validate(['subjectId' => ['sometimes', 'integer', 'exists:subjects,id']])['subjectId'] ?? null);
        $data = $request->validate([
            'lat' => [$bsl ? 'sometimes' : 'required', 'numeric', 'between:-90,90'],
            'lng' => [$bsl ? 'sometimes' : 'required', 'numeric', 'between:-180,180'],
            'radiusKm' => ['sometimes', 'numeric', 'gt:0', 'max:500'],
            'subjectId' => ['sometimes', 'integer', 'exists:subjects,id'],
        ]);
        if ($bsl) {
            return $this->bslSearchResponse('dashboard', $data, (int) $data['subjectId']);
        }
        $latitude = (float) $data['lat'];
        $longitude = (float) $data['lng'] === -180.0 ? 180.0 : (float) $data['lng'];
        $radiusKm = (float) ($data['radiusKm'] ?? 7);
        [$bounds, $bindings] = GeoBounds::sql($latitude, $longitude, $radiusKm * 1000, 'p');
        $results = collect();
        $counts = ['teacher' => 0, 'institute' => 0];

        foreach (['teacher', 'institute'] as $type) {
            $specificFields = $type === 'teacher'
                ? ['p.bio', 'p.rate_per_hour', 'p.linkedin_url', 'p.primary_subject_id']
                : ['p.description', 'p.starting_rate', 'p.linkedin_url', 'p.contact_person', 'p.instructors_text',
                    'p.website_url', 'p.institute_type', 'p.is_bsl', 'p.is_bsl_official', 'p.bsl_official_since'];
            $profiles = DB::table($type.'_profiles as p')
                ->join('users as u', 'u.id', '=', 'p.user_id')
                ->where('u.account_type', $type)
                ->whereNull('u.suspended_at')->whereNull('u.deactivated_at')
                ->whereNotNull('u.phone_verified_at')
                ->whereNotNull('u.profile_completed_at')
                ->where(function ($query) use ($type, $bounds, $bindings): void {
                    $query->whereRaw($bounds, $bindings)->whereNotNull('p.longitude');
                    if ($type === 'institute') {
                        $query->orWhere('p.is_bsl', true)->orWhere('p.is_bsl_official', true);
                    }
                })
                ->select([
                    'p.id', 'p.user_id', 'u.full_name', 'u.referral_points', 'p.currency', 'p.lesson_modes',
                    'p.latitude', 'p.longitude', 'p.address_text', 'p.city', 'p.state',
                    'p.country', 'p.country_code', 'p.slug', 'p.is_verified', 'p.verified_at',
                    'p.trial_days', 'p.rating_avg', 'p.rating_count', 'p.created_at', 'p.updated_at',
                    ...$specificFields,
                ])
                ->selectRaw("CASE WHEN u.avatar_status = 'approved' THEN u.avatar_url ELSE NULL END AS avatar_url")
                ->selectRaw('ST_Distance_Sphere(POINT(IF(p.longitude = -180, 180, p.longitude), p.latitude), POINT(?, ?)) AS distance_m', [$longitude, $latitude])
                ->having(function ($query) use ($type, $radiusKm): void {
                    $query->having('distance_m', '<=', $radiusKm * 1000);
                    if ($type === 'institute') {
                        $query->orHaving('is_bsl', true)->orHaving('is_bsl_official', true);
                    }
                })
                ->get();

            // Load subjects in bulk, rather than querying once per map marker.
            $subjects = $profiles->isEmpty() ? collect() : DB::table('profile_subjects as ps')
                ->join('subjects as s', 's.id', '=', 'ps.subject_id')
                ->where('ps.profile_type', $type)
                ->whereIn('ps.profile_id', $profiles->pluck('user_id'))
                ->select('ps.profile_id', 's.id', 's.name', 's.is_bsl')
                ->orderBy('s.name')->orderBy('s.id')->get()->groupBy('profile_id');

            foreach ($profiles as $profile) {
                $profile->profile_type = $type;
                $profile->latitude = $profile->latitude === null ? null : (float) $profile->latitude;
                $profile->longitude = $profile->longitude === null ? null : (float) $profile->longitude;
                $profile->distance_km = $profile->distance_m === null ? null : (float) $profile->distance_m / 1000;
                unset($profile->distance_m);
                $profile->lesson_modes = json_decode($profile->lesson_modes, true, 512, JSON_THROW_ON_ERROR);
                $rate = $type === 'teacher' ? 'rate_per_hour' : 'starting_rate';
                $profile->{$rate} = $profile->{$rate} === null ? null : (float) $profile->{$rate};
                $profile->price = $profile->{$rate};
                $profile->rating_avg = (float) $profile->rating_avg;
                $profile->rating_count = (int) $profile->rating_count;
                $profile->referral_points = (int) $profile->referral_points;
                $profile->is_verified = (bool) $profile->is_verified;
                $profile->trial_days = (int) $profile->trial_days;
                if ($type === 'teacher') {
                    $profile->primary_subject_id = $profile->primary_subject_id === null ? null : (int) $profile->primary_subject_id;
                } else {
                    $profile->is_bsl = (bool) $profile->is_bsl;
                    $profile->is_bsl_official = (bool) $profile->is_bsl_official;
                }
                $profile->subjects = $subjects->get($profile->user_id, collect())->map(static fn (object $subject): array => [
                    'id' => (int) $subject->id,
                    'name' => $subject->name,
                    'is_bsl' => (bool) $subject->is_bsl,
                ])->values()->all();
                $results->push($profile);
            }
            $counts[$type] = $profiles->count();
        }

        app(SearchAnalyticsRecorder::class)->record('dashboard', 'nearby_grid', null, null,
            $results->count(), $latitude, (float) $data['lng'], $radiusKm);

        return $this->providerResponse([
            'center' => ['latitude' => $latitude, 'longitude' => (float) $data['lng']],
            'radiusKm' => $radiusKm,
            'teacherCount' => $counts['teacher'],
            'instituteCount' => $counts['institute'],
            'totalCount' => $results->count(),
            'results' => $results->sortBy([
                static fn (object $a, object $b): int => (int) ($b->referral_points ?? 0)
                    <=> (int) ($a->referral_points ?? 0),
                static fn (object $a, object $b): int => (int) (($b->is_bsl ?? false) || ($b->is_bsl_official ?? false))
                    <=> (int) (($a->is_bsl ?? false) || ($a->is_bsl_official ?? false)),
                ['distance_km', 'asc'], ['profile_type', 'asc'], ['user_id', 'asc'],
            ])->values(),
        ]);
    }

    public function nearby(Request $request): JsonResponse
    {
        $bsl = $this->isBslSubject($request->validate(['subjectId' => ['sometimes', 'integer', 'exists:subjects,id']])['subjectId'] ?? null);
        $data = $request->validate([
            'lat' => [$bsl ? 'sometimes' : 'required', 'numeric', 'between:-90,90'],
            'lng' => [$bsl ? 'sometimes' : 'required', 'numeric', 'between:-180,180'],
            'radiusKm' => ['sometimes', 'numeric', 'gt:0', 'max:500'],
            'subjectId' => ['sometimes', 'integer', 'exists:subjects,id'],
            'q' => ['sometimes', 'string', 'max:200'],
            'freeOnly' => ['sometimes', 'in:true,false'],
        ]);
        if ($bsl && ! isset($data['lat'], $data['lng'])) {
            return $this->bslSearchResponse('nearby', $data, (int) $data['subjectId']);
        }
        $started = hrtime(true);
        $radiusMeters = ((float) ($data['radiusKm'] ?? 7)) * 1000;
        $longitude = (float) $data['lng'] === -180.0 ? 180.0 : (float) $data['lng'];
        [$bounds, $boundsBindings] = GeoBounds::sql((float) $data['lat'], $longitude, $radiusMeters, 'p');
        $branches = [];
        foreach ([['teacher', 'teacher_profiles', 'rate_per_hour'], ['institute', 'institute_profiles', 'starting_rate']] as [$type, $table, $price]) {
            $query = DB::table($table.' as p')
                ->join('users as u', 'u.id', '=', 'p.user_id')
                ->selectRaw('? AS profile_type', [$type])
                ->addSelect('p.id as profile_id')
                ->addSelect('u.referral_points')
                ->selectRaw('ST_Distance_Sphere(POINT(IF(p.longitude = -180, 180, p.longitude), p.latitude), POINT(?, ?)) AS distance_m', [$longitude, (float) $data['lat']])
                ->whereRaw($bounds, $boundsBindings)
                ->whereNotNull('p.longitude');

            if ($bsl) {
                // Use the same teacher eligibility rules as regular nearby search.
                if ($type === 'institute') {
                    $query->whereRaw('1 = 0');
                }
            }

            if (isset($data['subjectId'])) {
                $query->whereExists(function ($subjects) use ($type, $data): void {
                    $subjects->selectRaw('1')->from('profile_subjects as ps')
                        ->whereColumn('ps.profile_id', 'p.user_id')->where('ps.profile_type', $type)
                        ->where('ps.subject_id', $data['subjectId']);
                });
            }
            if (isset($data['q']) && $data['q'] !== '') {
                $query->whereExists(function ($names) use ($data): void {
                    $names->selectRaw('1')->from('users as name_match')
                        ->whereColumn('name_match.id', 'p.user_id')->where('name_match.full_name', 'like', '%'.$data['q'].'%');
                });
            }
            if (($data['freeOnly'] ?? 'false') === 'true') {
                $query->where('p.'.$price, 0);
            }
            // Each type contributes its highest-ranked 50 rows to the combined result set.
            $branches[] = $query->having('distance_m', '<=', $radiusMeters)
                ->orderByDesc('referral_points')->orderBy('distance_m')->orderBy('p.id')->limit(50);
        }
        $nearest = DB::query()->fromSub($branches[0]->unionAll($branches[1]), 'candidates')
            ->orderByDesc('referral_points')->orderBy('distance_m')->orderBy('profile_type')->orderBy('profile_id')->limit(50);
        $rows = DB::query()->fromSub($nearest, 'nearest')
            ->leftJoin('teacher_profiles as teacher', function ($join): void {
                $join->on('teacher.id', '=', 'nearest.profile_id')->where('nearest.profile_type', 'teacher');
            })
            ->leftJoin('institute_profiles as institute', function ($join): void {
                $join->on('institute.id', '=', 'nearest.profile_id')->where('nearest.profile_type', 'institute');
            })
            ->join('users as u', fn ($join) => $join->whereRaw('u.id = COALESCE(teacher.user_id, institute.user_id)'))
            ->selectRaw('STRAIGHT_JOIN nearest.profile_type, COALESCE(teacher.user_id, institute.user_id) AS user_id,
                COALESCE(teacher.id, institute.id) AS id,
                COALESCE(teacher.city, institute.city) AS city,
                COALESCE(teacher.state, institute.state) AS state,
                COALESCE(teacher.country, institute.country) AS country,
                COALESCE(teacher.latitude, institute.latitude) AS latitude,
                COALESCE(teacher.longitude, institute.longitude) AS longitude,
                COALESCE(teacher.currency, institute.currency) AS currency,
                COALESCE(teacher.lesson_modes, institute.lesson_modes) AS lesson_modes,
                COALESCE(institute.is_bsl, 0) AS is_bsl,
                COALESCE(institute.is_bsl_official, 0) AS is_bsl_official,
                COALESCE(teacher.rate_per_hour, institute.starting_rate) AS price,
                COALESCE(teacher.rating_avg, institute.rating_avg) AS rating_avg,
                COALESCE(teacher.rating_count, institute.rating_count) AS rating_count,
                COALESCE(teacher.is_verified, institute.is_verified) AS is_verified,
                COALESCE(teacher.trial_days, institute.trial_days) AS trial_days,
                nearest.referral_points, nearest.distance_m, u.full_name')
            ->selectRaw("CASE WHEN u.avatar_status = 'approved' THEN u.avatar_url ELSE NULL END AS avatar_url")
            ->orderByDesc('nearest.referral_points')->orderBy('nearest.distance_m')->orderBy('nearest.profile_type')->orderBy('nearest.profile_id')
            ->get()->map(static function (object $result): object {
                $result->price = $result->price === null ? null : (float) $result->price;
                $result->lesson_modes = json_decode($result->lesson_modes ?: '[]', true, 512, JSON_THROW_ON_ERROR);
                $result->is_bsl = (bool) $result->is_bsl;
                $result->is_bsl_official = (bool) $result->is_bsl_official;
                $result->referral_points = (int) $result->referral_points;
                $result->rating_avg = (float) $result->rating_avg;
                $result->rating_count = (int) $result->rating_count;
                $result->distance_km = $result->distance_m / 1000;
                unset($result->distance_m);

                return $result;
            });

        if ($bsl) {
            return $this->bslSearchResponse('nearby', $data, (int) $data['subjectId'], $rows);
        }

        app(SearchAnalyticsRecorder::class)->record('nearby', 'nearby_grid', null,
            isset($data['subjectId']) ? (int) $data['subjectId'] : null, $rows->count(),
            (float) $data['lat'], (float) $data['lng'], (float) ($data['radiusKm'] ?? 7),
            ($data['freeOnly'] ?? 'false') === 'true');

        return $this->providerResponse(['results' => $rows], includeSubjects: true)
            ->header('Server-Timing', 'search;dur='.round((hrtime(true) - $started) / 1000000, 2));
    }

    public function counts(Request $request): JsonResponse
    {
        $bsl = $this->isBslSubject($request->validate(['subjectId' => ['sometimes', 'integer', 'exists:subjects,id']])['subjectId'] ?? null);
        $data = $request->validate([
            'lat' => [$bsl ? 'sometimes' : 'required', 'numeric', 'between:-90,90'],
            'lng' => [$bsl ? 'sometimes' : 'required', 'numeric', 'between:-180,180'],
            'radiusKm' => ['sometimes', 'numeric', 'gt:0', 'max:500'],
            'subjectId' => ['sometimes', 'integer', 'exists:subjects,id'],
        ]);
        if ($bsl) {
            return $this->bslSearchResponse('counts', $data, (int) $data['subjectId']);
        }
        $radiusMeters = ((float) ($data['radiusKm'] ?? 7)) * 1000;
        $data['lng'] = (float) $data['lng'] === -180.0 ? 180.0 : (float) $data['lng'];
        [$bounds, $boundsBindings] = GeoBounds::sql((float) $data['lat'], (float) $data['lng'], $radiusMeters);
        $distance = 'ST_Distance_Sphere(POINT(IF(longitude = -180, 180, longitude), latitude), POINT(?, ?))';
        $sql = sprintf(
            'SELECT (SELECT count(*) FROM teacher_profiles WHERE %2$s AND longitude IS NOT NULL AND %1$s <= ?) AS teacher_count, (SELECT count(*) FROM institute_profiles WHERE %2$s AND longitude IS NOT NULL AND %1$s <= ?) AS institute_count',
            $distance, $bounds
        );

        return response()->json(DB::selectOne($sql, [
            ...$boundsBindings, (float) $data['lng'], (float) $data['lat'], $radiusMeters,
            ...$boundsBindings, (float) $data['lng'], (float) $data['lat'], $radiusMeters,
        ]));
    }

    public function otherCity(Request $request): JsonResponse
    {
        foreach (['country_id' => 'countryId', 'state_id' => 'stateId', 'city_id' => 'cityId'] as $snake => $camel) {
            if (! $request->exists($snake)) {
                continue;
            }
            if ($request->exists($camel) && (string) $request->input($camel) !== (string) $request->input($snake)) {
                throw ValidationException::withMessages([$snake => 'Conflicting location IDs.']);
            }
            $request->merge([$camel => $request->input($snake)]);
        }
        $locationIds = array_filter($request->validate(LocationIdentity::rules()), static fn ($id) => $id !== null);
        $request->merge(app(LocationIdentity::class)->normalize($locationIds));
        $bsl = $this->isBslSubject($request->validate(['subjectId' => ['sometimes', 'integer', 'exists:subjects,id']])['subjectId'] ?? null);
        $data = $request->validate([
            'city' => ['sometimes', 'required', 'string', 'max:160'],
            'state' => ['sometimes', 'required', 'string', 'max:160'],
            'country' => ['sometimes', 'required', 'string', 'max:160'],
            'subjectId' => ['sometimes', 'integer', 'exists:subjects,id'],
            'q' => ['sometimes', 'string', 'max:200'],
            'lat' => ['required_with:lng', 'numeric', 'between:-90,90'],
            'lng' => ['required_with:lat', 'numeric', 'between:-180,180'],
        ]);
        if ($locationIds === [] && ! isset($data['city']) && ! isset($data['state']) && ! isset($data['country'])) {
            throw ValidationException::withMessages(['city' => 'Provide a city, state, or country.']);
        }
        if ($bsl) {
            return $this->bslSearchResponse('otherCity', $data, (int) $data['subjectId']);
        }
        $branches = [];
        foreach (['teacher' => 'rate_per_hour', 'institute' => 'starting_rate'] as $type => $price) {
            // Filter each profile table before combining rows; join its user only once.
            $branch = DB::table($type.'_profiles as p')->join('users as u', 'u.id', '=', 'p.user_id')
                ->whereNull('u.suspended_at')->whereNull('u.deactivated_at')
                ->selectRaw('? AS profile_type', [$type])
                ->addSelect('p.user_id', 'u.full_name')
                ->selectRaw("CASE WHEN u.avatar_status = 'approved' THEN u.avatar_url ELSE NULL END AS avatar_url")
                ->addSelect('p.city', 'p.country')
                ->when(isset($data['lat']), fn ($query) => $query->addSelect('p.latitude', 'p.longitude'))
                ->selectRaw('p.'.$price.' AS price')
                ->addSelect('p.rating_avg', 'p.rating_count', 'p.is_verified', 'p.trial_days', 'u.referral_points')
                ->selectRaw($type === 'teacher' ? '0 AS is_bsl' : 'p.is_bsl');
            if ($locationIds !== []) {
                foreach (LocationIdentity::TABLES as $field => $_) {
                    if ($request->filled($field.'Id')) {
                        $branch->where('p.'.($field === 'subDistrict' ? 'sub_district' : $field).'_id', (int) $request->input($field.'Id'));
                    }
                }
                $branch->where(function ($modes) use ($type): void {
                    $modes->whereJsonContains('p.lesson_modes', 'online');
                    if ($type === 'institute') {
                        $modes->orWhere('p.is_bsl', true);
                    }
                });
            } else {
                $branch->where(function (Builder $locations) use ($type, $data): void {
                    if ($type === 'institute') {
                        $locations->where(function (Builder $bsl) use ($data): void {
                            $this->applyOtherCityTextLocation($bsl->where('p.is_bsl', 1), $data, true);
                        })->orWhere(function (Builder $regular) use ($data): void {
                            $this->applyOtherCityTextLocation($regular->where('p.is_bsl', 0)
                                ->whereJsonContains('p.lesson_modes', 'online'), $data);
                        });
                    } else {
                        $this->applyOtherCityTextLocation($locations->whereJsonContains('p.lesson_modes', 'online'), $data);
                    }
                });
            }
            if (isset($data['subjectId'])) {
                $branch->whereExists(function ($subjects) use ($type, $data): void {
                    $subjects->selectRaw('1')->from('profile_subjects as ps')
                        ->where('ps.profile_type', $type)->whereColumn('ps.profile_id', 'p.user_id')
                        ->where('ps.subject_id', $data['subjectId']);
                });
            }
            if (isset($data['q']) && $data['q'] !== '') {
                $branch->where('u.full_name', 'like', '%'.$data['q'].'%');
            }
            $branches[] = $branch;
        }
        $resultsQuery = DB::query()->fromSub($branches[0]->unionAll($branches[1]), 't');
        if (isset($data['lat'], $data['lng'])) {
            $longitude = (float) $data['lng'] === -180.0 ? 180.0 : (float) $data['lng'];
            $resultsQuery->addSelect('t.*')->selectRaw(
                'CASE WHEN t.latitude IS NOT NULL AND t.longitude IS NOT NULL THEN '
                .'ST_Distance_Sphere(POINT(IF(t.longitude = -180, 180, t.longitude), t.latitude), POINT(?, ?)) / 1000 '
                .'ELSE NULL END AS distance_km', [$longitude, (float) $data['lat']]
            )->orderByRaw('CASE WHEN t.latitude IS NULL OR t.longitude IS NULL THEN 1 ELSE 0 END')
                ->orderBy('distance_km')->orderByDesc('t.referral_points');
        } else {
            $resultsQuery->orderByDesc('t.referral_points')->orderByDesc('t.is_bsl')
                ->orderByRaw($this->weightedRating('t.rating_avg', 't.rating_count').' DESC');
        }
        $results = $resultsQuery->orderBy('t.user_id')->limit(50)->get()->all();
        foreach ($results as $result) {
            $result->is_bsl = (bool) $result->is_bsl;
            if (isset($data['lat'], $data['lng'])) {
                unset($result->latitude, $result->longitude);
            }
        }
        app(SearchAnalyticsRecorder::class)->record('other_city', 'city_or_country', $data['city'] ?? $data['state'] ?? $data['country'] ?? null,
            isset($data['subjectId']) ? (int) $data['subjectId'] : null, count($results), locationIds: LocationIdentity::columns($locationIds));

        return $this->providerResponse(['results' => $results], includeSubjects: true);
    }

    private function applyOtherCityTextLocation(Builder $query, array $data, bool $bsl = false): void
    {
        foreach (['city', 'state', 'country'] as $field) {
            if (isset($data[$field])) {
                if ($field === 'city' && ! $bsl && ! isset($data['state']) && ! isset($data['country'])) {
                    $query->where(fn (Builder $location) => $location->where('p.city', 'like', '%'.$data['city'].'%')
                        ->orWhere('p.country', 'like', '%'.$data['city'].'%'));

                    continue;
                }
                $query->whereRaw('LOWER(TRIM(p.'.$field.')) = LOWER(?)', [trim($data[$field])]);
            }
        }
    }

    public function bySubject(Request $request, int $subjectId): JsonResponse
    {
        $locationIds = array_filter($request->validate(LocationIdentity::rules()), static fn ($id) => $id !== null);
        $request->merge(app(LocationIdentity::class)->normalize($locationIds));
        $bsl = $this->isBslSubject($subjectId);
        $data = $request->validate([
            'tier' => ['required', 'in:nearby,city,state,country,other-countries'],
            'lat' => [Rule::excludeIf($bsl), 'required_with:lng', 'numeric', 'between:-90,90'],
            'lng' => [Rule::excludeIf($bsl), 'required_with:lat', 'numeric', 'between:-180,180'],
            'radiusKm' => [Rule::excludeIf($bsl), 'sometimes', 'numeric', 'gt:0', 'max:500'],
            'city' => [Rule::excludeIf($bsl), 'required_if:tier,city', 'string', 'max:160'],
            'state' => [Rule::excludeIf($bsl), 'required_if:tier,state', 'string', 'max:160'],
            'country' => [Rule::excludeIf($bsl), 'sometimes', 'required_if:tier,country', 'string', 'max:160'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:10000'],
            'perPage' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);
        if ($bsl) {
            return $this->bslSearchResponse('bySubject', $data, (int) $subjectId);
        }
        $base = <<<'SQL'
            WITH selected_profiles AS (
              SELECT profile_type, profile_id FROM profile_subjects WHERE subject_id = ?
            ), t AS (
              SELECT 'teacher' AS profile_type, user_id, latitude, longitude, city, state, country, 0 AS is_bsl,
                     teacher_profiles.country_id, teacher_profiles.state_id, teacher_profiles.city_id, teacher_profiles.district_id, teacher_profiles.sub_district_id, teacher_profiles.locality_id,
                     rate_per_hour AS price, rating_avg, rating_count, is_verified, trial_days,
                     referral_user.referral_points
              FROM teacher_profiles JOIN users referral_user ON referral_user.id = teacher_profiles.user_id
              WHERE /* teacher bounds */ EXISTS (SELECT 1 FROM selected_profiles ps WHERE ps.profile_type = 'teacher' AND ps.profile_id = teacher_profiles.user_id)
              UNION ALL
              SELECT 'institute' AS profile_type, user_id, latitude, longitude, city, state, country, is_bsl,
                     institute_profiles.country_id, institute_profiles.state_id, institute_profiles.city_id, institute_profiles.district_id, institute_profiles.sub_district_id, institute_profiles.locality_id,
                     starting_rate AS price, rating_avg, rating_count, is_verified, trial_days,
                     referral_user.referral_points
              FROM institute_profiles JOIN users referral_user ON referral_user.id = institute_profiles.user_id
              WHERE /* institute bounds */ institute_profiles.is_bsl = 0 AND EXISTS (SELECT 1 FROM selected_profiles ps WHERE ps.profile_type = 'institute' AND ps.profile_id = institute_profiles.user_id)
            ), matching AS (
              SELECT t.* FROM t
              WHERE t.is_bsl = 0
            )
            SQL;
        $tier = $data['tier'];
        if ($tier === 'nearby') {
            if (! isset($data['lat'], $data['lng'])) {
                if (isset($data['radiusKm'])) {
                    throw ValidationException::withMessages(['radiusKm' => 'Coordinates are required to apply a radius.']);
                }
                $sql = $base.' SELECT m.profile_type, m.user_id, u.full_name, '
                    .'CASE WHEN u.avatar_status = \'approved\' THEN u.avatar_url ELSE NULL END AS avatar_url, '
                    .'m.price, m.rating_avg, m.rating_count, m.is_verified, m.trial_days, m.referral_points, '
                    .'NULL AS distance_km, COUNT(*) OVER () AS match_count '
                    .'FROM matching m JOIN users u ON u.id = m.user_id '
                    .'ORDER BY m.referral_points DESC, '.$this->weightedRating('m.rating_avg', 'm.rating_count')
                    .' DESC, m.user_id ASC LIMIT 50';
                [$results, $totalCount] = $this->countedSubjectResults($sql, [$subjectId]);
                app(SearchAnalyticsRecorder::class)->record('subject', 'nearby_grid', null, $subjectId, $totalCount);

                return $this->providerResponse([
                    'tier' => $tier,
                    'totalCount' => $totalCount,
                    'results' => $results,
                ], includeSubjects: true);
            }
            $radiusMeters = ((float) ($data['radiusKm'] ?? 7)) * 1000;
            $data['lng'] = (float) $data['lng'] === -180.0 ? 180.0 : (float) $data['lng'];
            [$bounds, $boundsBindings] = GeoBounds::sql((float) $data['lat'], (float) $data['lng'], $radiusMeters);
            $base = str_replace(
                ['/* teacher bounds */', '/* institute bounds */'],
                [$bounds.' AND', $bounds.' AND'],
                $base,
            );
            $point = 'POINT(?, ?)';
            $sql = $base.sprintf(<<<'SQL'
                SELECT m.profile_type, m.user_id, u.full_name,
                       CASE WHEN u.avatar_status = 'approved' THEN u.avatar_url ELSE NULL END AS avatar_url,
                       m.price, m.rating_avg, m.rating_count, m.is_verified, m.trial_days, m.referral_points,
                       ST_Distance_Sphere(POINT(IF(m.longitude = -180, 180, m.longitude), m.latitude), %s) AS distance_m,
                       COUNT(*) OVER () AS match_count
                FROM matching m JOIN users u ON u.id = m.user_id
                WHERE m.latitude IS NOT NULL AND m.longitude IS NOT NULL
                  AND ST_Distance_Sphere(POINT(IF(m.longitude = -180, 180, m.longitude), m.latitude), %s) <= ?
                ORDER BY m.referral_points DESC, distance_m ASC, m.user_id ASC LIMIT 50
                SQL, $point, $point);
            $bindings = [
                $subjectId, ...$boundsBindings, ...$boundsBindings,
                (float) $data['lng'], (float) $data['lat'],
                (float) $data['lng'], (float) $data['lat'], $radiusMeters,
            ];
            [$results, $totalCount] = $this->countedSubjectResults($sql, $bindings);
            foreach ($results as $result) {
                $result->distance_km = $result->distance_m / 1000;
                unset($result->distance_m);
            }
            app(SearchAnalyticsRecorder::class)->record('subject', 'nearby_grid', null, $subjectId,
                $totalCount, (float) $data['lat'], (float) $data['lng'], (float) ($data['radiusKm'] ?? 7));

            return $this->providerResponse([
                'tier' => $tier,
                'totalCount' => $totalCount,
                'results' => $results,
            ], includeSubjects: true);
        }

        if (in_array($tier, ['city', 'state', 'country'], true)) {
            $column = ['city' => 'city', 'state' => 'state', 'country' => 'country'][$tier];
            $value = $data[$column];
            $identityPredicates = [];
            $identityValues = [];
            foreach (LocationIdentity::TABLES as $location => $_) {
                if ($request->filled($location.'Id')) {
                    $identityPredicates[] = 'm.'.($location === 'subDistrict' ? 'sub_district' : $location).'_id = ?';
                    $identityValues[] = (int) $request->input($location.'Id');
                }
            }
            $predicate = $identityPredicates === [] ? 'lower(m.'.$column.') = lower(?)' : implode(' AND ', $identityPredicates);
            $matchValues = $identityPredicates === [] ? [$value] : $identityValues;
            $sql = $base." SELECT m.profile_type, m.user_id, u.full_name, CASE WHEN u.avatar_status = 'approved' THEN u.avatar_url ELSE NULL END AS avatar_url, m.price, m.rating_avg, m.rating_count, m.is_verified, m.trial_days, m.referral_points, m.city, m.state, m.country, COUNT(*) OVER () AS match_count FROM matching m JOIN users u ON u.id = m.user_id WHERE $predicate ORDER BY m.referral_points DESC, ".$this->weightedRating('m.rating_avg', 'm.rating_count').' DESC, m.user_id ASC LIMIT 50';
            [$results, $totalCount] = $this->countedSubjectResults($sql, [$subjectId, ...$matchValues]);
            app(SearchAnalyticsRecorder::class)->record('subject', $tier, $value, $subjectId, $totalCount, locationIds: LocationIdentity::columns($locationIds));

            return $this->providerResponse([
                'tier' => $tier,
                'totalCount' => $totalCount,
                'results' => $results,
            ], includeSubjects: true);
        }

        if ($tier === 'other-countries') {
            if (! isset($data['country'])) {
                $page = (int) ($data['page'] ?? 1);
                $perPage = (int) ($data['perPage'] ?? 50);
                $offset = ($page - 1) * $perPage;
                $hasCoordinates = isset($data['lat'], $data['lng']);
                $longitude = $hasCoordinates ? ((float) $data['lng'] === -180.0 ? 180.0 : (float) $data['lng']) : null;
                $distance = $hasCoordinates
                    ? 'CASE WHEN m.latitude IS NOT NULL AND m.longitude IS NOT NULL THEN '
                        .'ST_Distance_Sphere(POINT(IF(m.longitude = -180, 180, m.longitude), m.latitude), POINT(?, ?)) / 1000 ELSE NULL END'
                    : 'NULL';
                $order = $hasCoordinates
                    ? 'distance_km IS NULL, distance_km ASC, m.referral_points DESC, m.user_id ASC'
                    : 'm.referral_points DESC, '.$this->weightedRating('m.rating_avg', 'm.rating_count').' DESC, m.user_id ASC';
                $totalCount = (int) DB::selectOne($base.' SELECT count(*) AS total_count FROM matching', [$subjectId])->total_count;
                $results = DB::select($base.' SELECT m.profile_type, m.user_id, u.full_name, '
                    .'CASE WHEN u.avatar_status = \'approved\' THEN u.avatar_url ELSE NULL END AS avatar_url, '
                    .'m.price, m.rating_avg, m.rating_count, m.is_verified, m.trial_days, m.referral_points, '
                    .'m.city, m.state, m.country, '.$distance.' AS distance_km '
                    .'FROM matching m JOIN users u ON u.id = m.user_id '
                    .'ORDER BY '.$order.' LIMIT '.$perPage.' OFFSET '.$offset,
                    $hasCoordinates ? [$subjectId, $longitude, (float) $data['lat']] : [$subjectId]);
                $countries = DB::select($base.' SELECT m.country_id, COALESCE(c.name, m.country) AS country, count(*) AS trainer_count FROM matching m LEFT JOIN countries c ON c.id = m.country_id WHERE m.country IS NOT NULL GROUP BY m.country_id, COALESCE(c.name, m.country) ORDER BY trainer_count DESC', [$subjectId]);
                app(SearchAnalyticsRecorder::class)->record('subject', $hasCoordinates ? 'world_distance' : 'other_countries', null, $subjectId,
                    $totalCount, $hasCoordinates ? (float) $data['lat'] : null, $hasCoordinates ? (float) $data['lng'] : null);

                return $this->providerResponse([
                    'tier' => $tier,
                    'page' => $page,
                    'perPage' => $perPage,
                    'totalCount' => $totalCount,
                    'countries' => $countries,
                    'results' => $results,
                ], includeSubjects: true);
            }
            if (isset($data['country'])) {
                $identityPredicates = [];
                $identityValues = [];
                foreach (LocationIdentity::TABLES as $location => $_) {
                    if ($request->filled($location.'Id')) {
                        $identityPredicates[] = 'm.'.($location === 'subDistrict' ? 'sub_district' : $location).'_id = ?';
                        $identityValues[] = (int) $request->input($location.'Id');
                    }
                }
                $countryPredicate = $identityPredicates === [] ? 'lower(m.country) = lower(?)' : implode(' AND ', $identityPredicates);
                $countryValues = $identityPredicates === [] ? [$data['country']] : $identityValues;
                $sql = $base.' SELECT m.profile_type, m.user_id, u.full_name, CASE WHEN u.avatar_status = \'approved\' THEN u.avatar_url ELSE NULL END AS avatar_url, m.price, m.rating_avg, m.rating_count, m.is_verified, m.trial_days, m.referral_points, m.city, m.country, COUNT(*) OVER () AS match_count FROM matching m JOIN users u ON u.id = m.user_id WHERE '.$countryPredicate.' ORDER BY m.referral_points DESC, '.$this->weightedRating('m.rating_avg', 'm.rating_count').' DESC, m.user_id ASC LIMIT 50';
                [$results, $totalCount] = $this->countedSubjectResults($sql, [$subjectId, ...$countryValues]);
                app(SearchAnalyticsRecorder::class)->record('subject', 'country', $data['country'], $subjectId, $totalCount, locationIds: LocationIdentity::columns($locationIds));

                return $this->providerResponse([
                    'tier' => $tier,
                    'country' => $data['country'],
                    'totalCount' => $totalCount,
                    'results' => $results,
                ], includeSubjects: true);
            }
        }

        return response()->json(['error' => 'Invalid search tier'], 400);
    }

    private function countedSubjectResults(string $sql, array $bindings): array
    {
        $results = DB::select($sql, $bindings);
        $totalCount = (int) ($results[0]->match_count ?? 0);
        foreach ($results as $result) {
            unset($result->match_count);
        }

        return [$results, $totalCount];
    }

    private function isBslSubject(?int $subjectId): bool
    {
        return $subjectId !== null && DB::table('subjects')->where('id', $subjectId)->where('is_bsl', true)->exists();
    }

    private function bslSearchResponse(string $endpoint, array $data, int $subjectId, ?Collection $nearbyTeachers = null): JsonResponse
    {
        // BSL subject searches deliberately bypass geographic and online-only restrictions.
        $query = DB::table('institute_profiles as p')->join('users as u', 'u.id', '=', 'p.user_id')
            ->where('p.is_bsl', true)->where('u.account_type', 'institute')->whereNull('u.suspended_at')->whereNull('u.deactivated_at')
            ->select('p.id', 'p.user_id', 'u.full_name', 'u.referral_points', 'p.city', 'p.state', 'p.country',
                'p.latitude', 'p.longitude', 'p.starting_rate', 'p.currency', 'p.lesson_modes', 'p.rating_avg',
                'p.rating_count', 'p.is_verified', 'p.trial_days', 'p.is_bsl', 'p.is_bsl_official', 'p.institute_type')
            ->selectRaw("'institute' AS profile_type, p.starting_rate AS price")
            ->selectRaw("CASE WHEN u.avatar_status = 'approved' THEN u.avatar_url ELSE NULL END AS avatar_url");
        if ($endpoint === 'otherCity') {
            $hasLocationId = false;
            foreach (LocationIdentity::TABLES as $field => $_) {
                if (request()->filled($field.'Id')) {
                    $query->where('p.'.($field === 'subDistrict' ? 'sub_district' : $field).'_id', (int) request()->input($field.'Id'));
                    $hasLocationId = true;
                }
            }
            if (! $hasLocationId) {
                $this->applyOtherCityTextLocation($query, $data, true);
            }
        }
        if (($data['freeOnly'] ?? 'false') === 'true') {
            $query->where('p.starting_rate', 0);
        }
        $rows = $query->orderByDesc('u.referral_points')->orderByDesc('p.is_bsl_official')->orderBy('p.id')->limit(1)->get();
        $count = $rows->count();
        if ($endpoint === 'counts') {
            return response()->json(['teacher_count' => 0, 'institute_count' => $count]);
        }
        foreach ($rows as $row) {
            $row->is_bsl = true;
            $row->is_bsl_official = (bool) $row->is_bsl_official;
            $row->lesson_modes = json_decode($row->lesson_modes, true, 512, JSON_THROW_ON_ERROR);
            $row->price = $row->price === null ? null : (float) $row->price;
            $row->starting_rate = $row->price;
            $row->distance_km = null;
            $row->subjects = DB::table('profile_subjects as ps')->join('subjects as s', 's.id', '=', 'ps.subject_id')
                ->where('ps.profile_type', 'institute')->where('ps.profile_id', $row->user_id)
                ->orderBy('s.name')->get(['s.id', 's.name', 's.is_bsl'])->map(fn ($subject) => [
                    'id' => (int) $subject->id, 'name' => $subject->name, 'is_bsl' => (bool) $subject->is_bsl,
                ])->all();
        }
        if ($endpoint === 'nearby' && $nearbyTeachers !== null) {
            $rows = $rows->concat($nearbyTeachers)->sortBy([
                static fn (object $a, object $b): int => (int) ($b->referral_points ?? 0)
                    <=> (int) ($a->referral_points ?? 0),
                static fn (object $a, object $b): int => (int) (($b->is_bsl ?? false) || ($b->is_bsl_official ?? false))
                    <=> (int) (($a->is_bsl ?? false) || ($a->is_bsl_official ?? false)),
                static fn (object $a, object $b): int => (float) ($a->distance_km ?? INF)
                    <=> (float) ($b->distance_km ?? INF),
                ['profile_type', 'asc'], ['user_id', 'asc'],
            ])->values();
            $count = $rows->count();
        }
        app(SearchAnalyticsRecorder::class)->record($endpoint === 'bySubject' ? 'subject' : ($endpoint === 'otherCity' ? 'other_city' : $endpoint),
            $data['tier'] ?? ($endpoint === 'otherCity' ? 'city_or_country' : 'nearby_grid'),
            $data['city'] ?? $data['state'] ?? $data['country'] ?? null, $subjectId, $count,
            locationIds: LocationIdentity::columns(array_filter(request()->only(array_map(fn ($field) => $field.'Id', array_keys(LocationIdentity::TABLES))), static fn ($id) => $id !== null)));
        if ($endpoint === 'bySubject' && $data['tier'] === 'other-countries' && ! isset($data['country'])) {
            $countries = $rows->whereNotNull('country')->map(fn ($row) => [
                'country' => $row->country, 'trainer_count' => 1,
            ])->values();
            $page = (int) ($data['page'] ?? 1);
            $perPage = (int) ($data['perPage'] ?? 50);

            return $this->providerResponse([
                'tier' => $data['tier'], 'countries' => $countries,
                'page' => $page, 'perPage' => $perPage, 'totalCount' => $count,
                'results' => $rows->slice(($page - 1) * $perPage, $perPage)->values(),
            ]);
        }
        $response = ['results' => $rows];
        if ($endpoint === 'dashboard') {
            $response += ['center' => ['latitude' => isset($data['lat']) ? (float) $data['lat'] : null,
                'longitude' => isset($data['lng']) ? (float) $data['lng'] : null],
                'radiusKm' => (float) ($data['radiusKm'] ?? 7), 'teacherCount' => 0, 'instituteCount' => $count, 'totalCount' => $count];
        }
        if ($endpoint === 'bySubject') {
            $response += ['tier' => $data['tier'], 'totalCount' => $count];
            if (isset($data['country'])) {
                $response['country'] = $data['country'];
            }
        }

        return $this->providerResponse($response, includeSubjects: $endpoint === 'nearby' && $nearbyTeachers !== null);
    }

    private function providerResponse(array $data, bool $includeSubjects = false): JsonResponse
    {
        if ($includeSubjects && count($data['results']) > 0) {
            $idsByType = collect($data['results'])->groupBy('profile_type')
                ->map(fn ($rows) => $rows->pluck('user_id')->unique());
            $subjects = DB::table('profile_subjects as ps')
                ->join('subjects as s', 's.id', '=', 'ps.subject_id')
                ->where(function ($query) use ($idsByType): void {
                    foreach ($idsByType as $type => $ids) {
                        $query->orWhere(fn ($branch) => $branch->where('ps.profile_type', $type)
                            ->whereIn('ps.profile_id', $ids));
                    }
                })
                ->orderBy('s.name')->orderBy('s.id')
                ->get(['ps.profile_type', 'ps.profile_id', 's.id', 's.name', 's.is_bsl'])
                ->groupBy(['profile_type', 'profile_id']);
            foreach ($data['results'] as $row) {
                $matches = $subjects->get($row->profile_type)?->get($row->user_id) ?? collect();
                $row->subjects = $matches->map(static fn ($subject) => [
                    'id' => (int) $subject->id,
                    'name' => $subject->name,
                    'is_bsl' => (bool) $subject->is_bsl,
                ])->all();
            }
        }
        foreach (['teacher', 'institute'] as $type) {
            $ids = collect($data['results'])->where('profile_type', $type)->pluck('user_id');
            if ($ids->isEmpty()) {
                continue;
            }
            $locations = DB::table($type.'_profiles')->whereIn('user_id', $ids)
                ->get(['user_id', 'country_id', 'state_id', 'city_id', 'district_id', 'sub_district_id', 'locality_id',
                    'youtube_url', 'linkedin_url'])->keyBy('user_id');
            foreach ($data['results'] as $row) {
                if ($row->profile_type !== $type) {
                    continue;
                }
                $profile = $locations->get($row->user_id);
                $row->youtube_url = $profile?->youtube_url;
                $row->linkedin_url = $profile?->linkedin_url;
                foreach (LocationIdentity::TABLES as $field => $_) {
                    $column = $field === 'subDistrict' ? 'sub_district_id' : $field.'_id';
                    $value = $profile?->$column;
                    $row->$column = $value === null ? null : (int) $value;
                }
            }
        }
        LocationIdentity::display($data['results'], PublicLanguages::resolve(request(), 'en'));
        $data['results'] = app(UserPresence::class)->decorate($data['results']);
        $teacherIds = [];
        foreach ($data['results'] as $row) {
            if (property_exists($row, 'referral_points')) {
                ReferralRating::decorate($row);
            }
            if (property_exists($row, 'rating_count')) {
                $row->rating_count = (int) $row->rating_count;
            }
            if (($row->profile_type ?? null) === 'teacher' && isset($row->user_id)) {
                $teacherIds[] = $row->user_id;
            }
        }
        if ($teacherIds !== []) {
            $names = DB::table('teacher_profiles')->whereIn('user_id', array_unique($teacherIds))
                ->pluck('listing_name', 'user_id');
            foreach ($data['results'] as $row) {
                if (($row->profile_type ?? null) === 'teacher') {
                    $row->listing_name = $names[$row->user_id] ?? null;
                    $row->full_name = $row->listing_name ?: $row->full_name;
                }
            }
        }

        return response()->json($data)->header('Cache-Control', 'no-store');
    }

    private function weightedRating(string $averageColumn, string $countColumn): string
    {
        return "($countColumn * COALESCE($averageColumn, 0) + ".self::MIN_VOTES.' * '.self::PRIOR_RATING.") / ($countColumn + ".self::MIN_VOTES.')';
    }
}
