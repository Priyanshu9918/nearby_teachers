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

        app(TemplatePush::class)->send((int) $user->id, 'A02-N', 'Welcome, '.$this->name($user->full_name ?? null, 'there').'! 👋', 'Choose a subject and see teachers near you in 30 seconds.', 'search', [], 'A02:'.$user->id);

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

        app(TemplatePush::class)->send((int) $user->id, $type === 'teacher' ? 'A03-N' : 'A04-N',
            $type === 'teacher' ? 'Your profile is live 🎉' : ($profile->listing_name ?? 'Your institute').' is live 🎉',
            $type === 'teacher' ? 'Students near you can now find you. Share your page to earn referral points and move up.' : 'Add every subject you teach so you appear in more searches.',
            $type === 'teacher' ? 'share_profile' : 'edit_profile', ['profile_url' => $url], 'profile-live:'.$user->id);

        $common = [
            'name' => $this->name($user->full_name ?? null, 'there'),
            'profile_link' => $url,
            'android_url' => self::ANDROID_URL,
            'iphone_url' => self::IPHONE_URL,
        ];

        if ($type === 'teacher') {
            \App\Jobs\NotifyNearbyTeacher::dispatch((int) $user->id);
            $this->queue('teacher_profile_live', (string) ($user->email ?? ''), $common);

            return;
        }

        $this->queue('institute_profile_live', (string) ($user->email ?? ''), [
            ...$common,
            'institute_name' => $this->name($profile->listing_name ?? null, $this->name($user->full_name ?? null, 'Your institute')),
        ]);
    }

    public function newStudentEnquiry(object $student, int $providerId, ?int $conversationId = null): void
    {
        if (! in_array($student->account_type ?? null, ['learner', 'student'], true)) {
            return;
        }

        $provider = DB::table('users')->where('id', $providerId)
            ->whereIn('account_type', ['teacher', 'institute'])
            ->whereNull('suspended_at')->whereNull('deactivated_at')
            ->first(['id', 'account_type', 'full_name', 'email']);
        if ($provider === null) {
            return;
        }

        $context = $conversationId === null ? ['subject' => 'tuition', 'area' => 'your area']
            : app(NotificationContext::class)->conversation($conversationId);
        $subject = $context['subject'];
        $area = $context['area'];

        app(TemplatePush::class)->send($providerId, 'A05-N', 'New enquiry 📩',
            $this->name($student->full_name ?? null, 'A student').' wants '.$this->name($subject, 'your subject').' classes near '.$area.'. Tap to reply.',
            'enquiry', ['student_id' => $student->id, 'conversation_id' => $conversationId ?? ''], 'A05:'.($conversationId ?? $student->id.':'.$providerId));

        $this->queue('student_enquiry', (string) $provider->email, [
            'name' => $this->name($provider->full_name ?? null, 'there'),
            'student_name' => $this->name($student->full_name ?? null, 'A student'),
            '_conversation_id' => $conversationId,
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

        DB::transaction(function () use ($template, $recipient, $data): void {
            $user = DB::table('users')->where('email', $recipient)->lockForUpdate()->first(['id']);
            if ($user === null) { return; }
            $id = match ($template) {
                'learner_welcome' => 'A02-E', 'teacher_profile_live' => 'A03-E',
                'institute_profile_live' => 'A04-E', 'student_enquiry' => 'A05-E',
            };
            $key = 'email:'.$id.':'.$user->id.':'.($data['_conversation_id'] ?? 'once');
            if (DB::table('notification_dispatches')->where('dedupe_key', $key)->exists()) { return; }
            DB::table('notification_dispatches')->insert(['user_id' => $user->id, 'template_id' => $id, 'dedupe_key' => $key, 'created_at' => now()]);
            app(\App\Reporting\BusinessActivityRecorder::class)->record('notification.dispatched', $user->id, null,
                after: ['template_id' => $id, 'channel' => 'email']);
            SendNearbyTeacherEmail::dispatch($template, $recipient, $data);
        });
    }

    private function name(mixed $value, string $fallback): string
    {
        $value = trim((string) $value);

        return $value !== '' ? $value : $fallback;
    }
}
