<?php

namespace App\Services;

use App\Jobs\SendPushCampaign;
use App\Reporting\BusinessActivityRecorder;
use Illuminate\Support\Facades\DB;

final class TemplatePush
{
    public function send(int $userId, string $template, string $title, string $body, string $screen, array $data = [], ?string $dedupeKey = null): ?int
    {
        if (! config('services.nearby_teacher.firebase_messaging_enabled')) {
            return null;
        }
        return DB::transaction(function () use ($userId, $template, $title, $body, $screen, $data, $dedupeKey): ?int {
            $user = DB::table('users')->where('id', $userId)->lockForUpdate()->first(['id', 'suspended_at', 'deactivated_at']);
            if ($user === null || $user->suspended_at !== null || $user->deactivated_at !== null) {
                return null;
            }
            if ($dedupeKey !== null && DB::table('notification_dispatches')->where('dedupe_key', $dedupeKey)->exists()) {
                return null;
            }
            $filters = ['user_id' => $userId];
            $count = app(PushAudience::class)->query('user', $filters)->count();
            if ($count === 0) {
                return null;
            }
            $id = DB::table('push_campaigns')->insertGetId([
                'title' => mb_substr($title, 0, 120), 'body' => $body,
                'data' => json_encode(['template_id' => $template, 'screen' => $screen] + array_map('strval', $data), JSON_THROW_ON_ERROR),
                'target_type' => 'user', 'target_filters' => json_encode($filters, JSON_THROW_ON_ERROR),
                'recipient_count' => $count, 'status' => 'queued', 'queued_at' => now(),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            app(BusinessActivityRecorder::class)->record('push.campaign_queued', $id, null,
                relatedUserId: $userId, after: ['target_type' => 'user', 'recipient_count' => $count,
                    'title_length' => mb_strlen($title), 'body_length' => mb_strlen($body)]);
            if ($dedupeKey !== null) {
                DB::table('notification_dispatches')->insert(['user_id' => $userId, 'template_id' => $template,
                    'dedupe_key' => $dedupeKey, 'campaign_id' => $id, 'created_at' => now()]);
            }
            app(BusinessActivityRecorder::class)->record('notification.dispatched', $userId, null,
                after: ['template_id' => $template, 'channel' => 'push']);
            DB::afterCommit(static fn () => SendPushCampaign::dispatch($id)->onQueue('push'));
            return $id;
        });
    }
}
