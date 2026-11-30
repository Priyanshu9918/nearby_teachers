<?php

namespace App\Jobs;

use App\Services\PasswordResetLinks;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use RuntimeException;

class SendPasswordResetLink implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;
    public int $timeout = 30;

    public function __construct(public int $linkId, public string $token)
    {
        $this->onQueue('notifications');
        $this->afterCommit();
    }

    public function backoff(): array
    {
        return [10, 30, 60];
    }

    public function handle(): void
    {
        $link = DB::table('password_reset_links as l')->join('users as u', 'u.id', '=', 'l.user_id')
            ->where('l.id', $this->linkId)->whereNull('l.consumed_at')->where('l.expires_at', '>', now())
            ->whereColumn('l.email', 'u.email')->whereNull('u.suspended_at')->whereNull('u.deactivated_at')
            ->select('l.email')->first();
        if ($link === null) {
            return;
        }
        if (in_array(config('mail.default'), ['log', 'null'], true)) {
            throw new RuntimeException('Password reset delivery requires a configured mail transport.');
        }
        $url = PasswordResetLinks::url($this->token);
        Mail::raw("Reset your Nearby Teacher password using this link:\n{$url}\n\nThis link expires in 10 minutes and works once. If you did not request it, ignore this email.",
            fn ($message) => $message->to($link->email)->subject('Nearby Teacher password reset link'));
    }
}
