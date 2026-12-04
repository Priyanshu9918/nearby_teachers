<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Mail;
use InvalidArgumentException;

final class SendNearbyTeacherEmail implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    public function __construct(
        public string $template,
        public string $recipient,
        public array $data = [],
    ) {
        $this->onQueue('notifications')->afterCommit();
    }

    public function backoff(): array
    {
        return [10, 30, 60];
    }

    public function handle(): void
    {
        self::deliver($this->template, $this->recipient, $this->data);
    }

    public static function deliver(string $template, string $recipient, array $data): void
    {
        $value = static fn (string $key): string => trim((string) ($data[$key] ?? ''));
        [$view, $subject] = match ($template) {
            'login_code' => ['emails.nearby_teacher.login-code', $value('otp').' is your Nearby Teacher login code'],
            'learner_welcome' => ['emails.nearby_teacher.learner-welcome', 'Welcome to Nearby Teacher, '.$value('name')],
            'teacher_profile_live' => ['emails.nearby_teacher.teacher-profile-live', 'Your teacher profile is live, '.$value('name').' 🎉'],
            'institute_profile_live' => ['emails.nearby_teacher.institute-profile-live', $value('institute_name').' is now live on Nearby Teacher'],
            'student_enquiry' => ['emails.nearby_teacher.student-enquiry', 'New enquiry: '.$value('subject').' near '.$value('area')],
            default => throw new InvalidArgumentException('Unknown Nearby Teacher email template.'),
        };

        Mail::send($view, $data, function ($message) use ($recipient, $subject): void {
            $message->to($recipient)->subject($subject);
        });
    }
}
