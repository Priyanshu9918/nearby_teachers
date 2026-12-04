<?php

namespace App\Services;

use App\Jobs\SendNearbyTeacherEmail;
use Illuminate\Support\Facades\DB;

final class NearbyTeacherEmails
{
    private const ANDROID_URL = 'https://play.google.com/store/apps/details?id=com.bsl_nearbyteacher';

    private const IPHONE_URL = 'https://apps.apple.com/us/app/nearby-teacher-find-a-tutor/id6831135816';

    public function sendLoginCodeNow(string $recipient, string $code): void
    {
        if (! filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        SendNearbyTeacherEmail::deliver('login_code', $recipient, [
            'otp' => $code,
            'android_url' => self::ANDROID_URL,
            'iphone_url' => self::IPHONE_URL,
        ]);
    }

    public function learnerWelcome(object $user): void
    {
        if (! in_array($user->account_type ?? null, ['learner', 'student'], true)) {
            return;
        }

        $this->queue('learner_welcome', (string) ($user->email ?? ''), [
            'name' => $this->name($user->full_name ?? null, 'there'),
            'android_url' => self::ANDROID_URL,
            'iphone_url' => self::IPHONE_URL,
        ]);
    }

    public function profileWentLive(object $user, object $profile, string $type): void
    {
        if (! in_array($type, ['teacher', 'institute'], true)) {
            return;
        }

        $url = $type === 'teacher'
            ? TeacherPublicPages::urls($profile)['teacherProfileUrl']
            : InstitutePublicPages::urls($profile)['instituteSeoUrl'];
        if (! filled($url)) {
            return;
        }

        $common = [
            'name' => $this->name($user->full_name ?? null, 'there'),
            'profile_link' => $url,
            'android_url' => self::ANDROID_URL,
            'iphone_url' => self::IPHONE_URL,
        ];

        if ($type === 'teacher') {
            $this->queue('teacher_profile_live', (string) ($user->email ?? ''), $common);

            return;
        }

        $this->queue('institute_profile_live', (string) ($user->email ?? ''), [
            ...$common,
            'institute_name' => $this->name($profile->listing_name ?? null, $this->name($user->full_name ?? null, 'Your institute')),
        ]);
    }

    public function newStudentEnquiry(object $student, int $providerId): void
    {
        if (! in_array($student->account_type ?? null, ['learner', 'student'], true)) {
            return;
        }

        $provider = DB::table('users')->where('id', $providerId)
            ->whereIn('account_type', ['teacher', 'institute'])
            ->whereNull('suspended_at')->whereNull('deactivated_at')
            ->first(['id', 'account_type', 'full_name', 'email']);
        if ($provider === null || ! filled($provider->email)) {
            return;
        }

        $profileTable = $provider->account_type === 'teacher' ? 'teacher_profiles' : 'institute_profiles';
        $columns = ['listing_name', 'locality', 'district', 'city'];
        if ($provider->account_type === 'teacher') {
            $columns[] = 'primary_subject_id';
        }
        $profile = DB::table($profileTable)->where('user_id', $providerId)->first($columns);
        $subjectQuery = DB::table('profile_subjects as ps')
            ->join('subjects as s', 's.id', '=', 'ps.subject_id')
            ->where('ps.profile_type', $provider->account_type)
            ->where('ps.profile_id', $providerId);
        if ($provider->account_type === 'teacher' && filled($profile?->primary_subject_id)) {
            $subjectQuery->orderByRaw('CASE WHEN ps.subject_id = ? THEN 0 ELSE 1 END', [$profile->primary_subject_id]);
        }
        $subject = $subjectQuery->orderBy('ps.subject_id')->value('s.name');
        $area = collect([$profile->locality ?? null, $profile->district ?? null, $profile->city ?? null])
            ->first(fn ($value) => filled($value));

        $this->queue('student_enquiry', (string) $provider->email, [
            'name' => $this->name($provider->full_name ?? null, 'there'),
            'student_name' => $this->name($student->full_name ?? null, 'A student'),
            'subject' => $this->name($subject, 'your subject'),
            'area' => $this->name($area, 'your area'),
            'android_url' => self::ANDROID_URL,
            'iphone_url' => self::IPHONE_URL,
        ]);
    }

    private function queue(string $template, string $recipient, array $data): void
    {
        if (! filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        SendNearbyTeacherEmail::dispatch($template, $recipient, $data);
    }

    private function name(mixed $value, string $fallback): string
    {
        $value = trim((string) $value);

        return $value !== '' ? $value : $fallback;
    }
}
