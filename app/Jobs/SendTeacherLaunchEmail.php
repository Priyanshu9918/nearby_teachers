<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;

final class SendTeacherLaunchEmail implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $userId, public int $subjectId)
    {
        $this->onQueue('notifications')->afterCommit();
    }

    public function handle(): void
    {
        $user = DB::table('users as u')->join('notification_states as n', 'n.user_id', '=', 'u.id')
            ->where('u.id', $this->userId)->where('u.account_type', 'teacher')->where('n.marketing_email', true)
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('profile_subjects as ps')->whereColumn('ps.profile_id', 'u.id')->where('ps.profile_type', 'teacher')->where('ps.subject_id', $this->subjectId))
            ->whereNull('u.suspended_at')->whereNull('u.deactivated_at')->whereNotNull('u.email_verified_at')
            ->first(['u.email', 'u.full_name']);
        $subject = DB::table('subjects')->where('id', $this->subjectId)->value('name');
        if ($user === null || ! filter_var($user->email, FILTER_VALIDATE_EMAIL) || ! $subject) { return; }
        Mail::send('emails.nearby_teacher.teacher-launch', ['name' => $user->full_name, 'subject' => $subject,
            'unsubscribe_link' => URL::signedRoute('email.unsubscribe', ['user' => $this->userId])],
            fn ($mail) => $mail->to($user->email)->subject('Students near you are looking for a '.$subject.' teacher'));
    }
}
