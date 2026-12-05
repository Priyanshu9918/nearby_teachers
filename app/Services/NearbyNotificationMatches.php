<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class NearbyNotificationMatches
{
    public static function distance(float $a, float $b, float $c, float $d): float
    {
        $h = sin(deg2rad($c - $a) / 2) ** 2 + cos(deg2rad($a)) * cos(deg2rad($c)) * sin(deg2rad($d - $b) / 2) ** 2;
        return 6371 * 2 * asin(min(1, sqrt($h)));
    }

    public function eligible(object $state): bool
    {
        return $state->subject_id !== null && $state->latitude !== null && $state->longitude !== null
            && $state->radius_km !== null && $state->radius_km > 0;
    }

    public function teachers(object $state): Builder
    {
        return DB::table('teacher_profiles as p')->join('users as u', 'u.id', '=', 'p.user_id')
            ->where('u.account_type', 'teacher')->whereNull('u.suspended_at')->whereNull('u.deactivated_at')
            ->whereNotNull('u.phone_verified_at')->whereNotNull('u.profile_completed_at')
            ->where('p.is_profile_complete', true)->whereNotNull('p.public_page_slug')
            ->whereNotNull('p.latitude')->whereNotNull('p.longitude')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('profile_subjects as ps')
                ->whereColumn('ps.profile_id', 'p.user_id')->where('ps.profile_type', 'teacher')->where('ps.subject_id', $state->subject_id))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('blocks as b')
                ->where(fn ($q) => $q->where(fn ($q) => $q->where('b.blocker_id', $state->user_id)->whereColumn('b.blocked_id', 'u.id'))
                    ->orWhere(fn ($q) => $q->where('b.blocked_id', $state->user_id)->whereColumn('b.blocker_id', 'u.id'))))
            ->select('p.id', 'p.user_id', 'p.latitude', 'p.longitude', 'u.full_name');
    }

    public function within(object $state, object $teacher): bool
    {
        return $this->eligible($state) && self::distance((float) $state->latitude, (float) $state->longitude,
            (float) $teacher->latitude, (float) $teacher->longitude) <= (float) $state->radius_km;
    }

    public function newCount(object $state): int
    {
        if (! $this->eligible($state)) {
            return 0;
        }
        $count = 0;
        $this->teachers($state)->whereExists(fn ($q) => $q->selectRaw('1')->from('business_activity as ba')
            ->where('ba.event', 'teacher.profile_published')->whereColumn('ba.actor_user_id', 'u.id')
            ->where('ba.created_at', '>=', now()->subDays(30)))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('business_activity as old')->where('old.event', 'teacher.profile_published')->whereColumn('old.actor_user_id', 'u.id')->where('old.created_at', '<', now()->subDays(30)))
            ->orderBy('p.id')->chunkById(200, function ($rows) use ($state, &$count): void {
                foreach ($rows as $teacher) {
                    if ($this->within($state, $teacher)) { $count++; }
                }
            }, 'p.id', 'id');
        return $count;
    }
}
