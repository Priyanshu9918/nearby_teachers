<?php

namespace App\Services;

use App\Jobs\RevokeChatSessions;
use App\Jobs\SendPasswordResetLink;
use App\Reporting\BusinessActivityRecorder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

class PasswordResetLinks
{
    public static function url(string $token): string
    {
        return url('/reset-password/'.$token);
    }

    public function request(string $email): ?string
    {
        $mailer = config('mail.default');
        $withoutDelivery = blank($mailer) || in_array($mailer, ['log', 'null'], true)
            || ($mailer === 'smtp' && ! config('mail.smtp_configured'));
        $responseMode = $withoutDelivery && app()->environment(['local', 'testing']);
        if ($withoutDelivery && ! $responseMode) {
            throw new ServiceUnavailableHttpException(null, 'Email delivery is not configured.');
        }
        $token = bin2hex(random_bytes(32));
        $issued = DB::transaction(function () use ($email, $token, $responseMode): bool {
            $user = DB::table('users')->where('email', $email)->lockForUpdate()->first();
            if ($user === null || $user->suspended_at !== null || $user->deactivated_at !== null) {
                return false;
            }
            DB::table('password_reset_links')->where('user_id', $user->id)->whereNull('consumed_at')
                ->update(['consumed_at' => now()]);
            $id = DB::table('password_reset_links')->insertGetId([
                'user_id' => $user->id, 'email' => $email, 'token_hash' => hash('sha256', $token),
                'expires_at' => now()->addMinutes(10), 'created_at' => now(),
            ]);
            if (! $responseMode) {
                SendPasswordResetLink::dispatch($id, $token);
            }
            return true;
        });

        return $responseMode && $issued ? $token : null;
    }

    public function valid(string $token): bool
    {
        if (! preg_match('/\A[a-f0-9]{64}\z/D', $token)) {
            return false;
        }
        return DB::table('password_reset_links as l')->join('users as u', 'u.id', '=', 'l.user_id')
            ->where('l.token_hash', hash('sha256', $token))->whereNull('l.consumed_at')
            ->where('l.expires_at', '>', now())->whereColumn('l.email', 'u.email')
            ->whereNull('u.suspended_at')->whereNull('u.deactivated_at')->exists();
    }

    public function reset(string $token, string $password): bool
    {
        if (! preg_match('/\A[a-f0-9]{64}\z/D', $token)) {
            return false;
        }
        return DB::transaction(function () use ($token, $password): bool {
            $link = DB::table('password_reset_links')->where('token_hash', hash('sha256', $token))
                ->lockForUpdate()->first();
            if ($link === null || $link->consumed_at !== null || now()->greaterThanOrEqualTo($link->expires_at)) {
                return false;
            }
            $user = DB::table('users')->where('id', $link->user_id)->lockForUpdate()->first();
            if ($user === null || $user->email !== $link->email || $user->suspended_at !== null || $user->deactivated_at !== null) {
                return false;
            }
            $version = $user->auth_version + 1;
            DB::table('users')->where('id', $user->id)->update([
                'password_hash' => Hash::make($password), 'email_verified_at' => now(),
                'auth_version' => $version, 'auth_tokens_invalid_before' => now(), 'is_online' => false, 'updated_at' => now(),
            ]);
            DB::table('password_reset_links')->where('user_id', $user->id)->whereNull('consumed_at')
                ->update(['consumed_at' => now()]);
            DB::table('email_otp_codes')->where('user_id', $user->id)->whereNull('consumed_at')
                ->update(['consumed_at' => now()]);
            app(BusinessActivityRecorder::class)->record('auth.password_reset', $user->id, $user->id, $user->id,
                ['auth_version' => $user->auth_version], ['auth_version' => $version]);
            RevokeChatSessions::dispatch($user->id, $version)->afterCommit();
            return true;
        });
    }
}
