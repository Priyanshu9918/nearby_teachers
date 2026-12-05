<?php

namespace App\Console\Commands;

use App\Jobs\SendTeacherLaunchEmail;
use App\Reporting\BusinessActivityRecorder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class SendTeacherLaunchCampaign extends Command
{
    protected $signature = 'notifications:teacher-launch {subject : Numeric subject ID} {--send : Queue emails; otherwise preview count only}';
    protected $description = 'Preview or queue a single launch email for opted-in verified teacher accounts';

    public function handle(): int
    {
        $subject = filter_var($this->argument('subject'), FILTER_VALIDATE_INT);
        if (! $subject || ! DB::table('subjects')->where('id', $subject)->exists()) {
            $this->error('Supply an existing numeric subject ID.'); return self::FAILURE;
        }
        $query = DB::table('users as u')->join('notification_states as n', 'n.user_id', '=', 'u.id')
            ->where('u.account_type', 'teacher')->where('n.marketing_email', true)->whereNotNull('u.email_verified_at')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('profile_subjects as ps')->whereColumn('ps.profile_id', 'u.id')->where('ps.profile_type', 'teacher')->where('ps.subject_id', $subject))
            ->whereNotNull('u.email')->whereNull('u.suspended_at')->whereNull('u.deactivated_at');
        $this->info('Eligible accounts: '.$query->count());
        if (! $this->option('send')) { return self::SUCCESS; }
        $query->select('u.id')->orderBy('u.id')->chunkById(100, function ($users) use ($subject): void {
            foreach ($users as $user) {
                DB::transaction(function () use ($user, $subject): void {
                    DB::table('users')->where('id', $user->id)->lockForUpdate()->first(['id']);
                    $key = 'B02:'.$user->id; // Launch announcement is sent once, across subject campaigns.
                    if (DB::table('notification_dispatches')->where('dedupe_key', $key)->exists()) { return; }
                    DB::table('notification_dispatches')->insert(['user_id' => $user->id, 'template_id' => 'B02-E', 'dedupe_key' => $key, 'created_at' => now()]);
                    app(BusinessActivityRecorder::class)->record('notification.dispatched', $user->id, null,
                        after: ['template_id' => 'B02-E', 'channel' => 'email']);
                    SendTeacherLaunchEmail::dispatch((int) $user->id, (int) $subject);
                });
            }
        }, 'u.id', 'id');
        return self::SUCCESS;
    }
}
