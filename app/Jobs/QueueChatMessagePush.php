<?php

namespace App\Jobs;

use App\Reporting\BusinessActivityRecorder;
use App\Services\PushAudience;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

/** Create a push campaign for one committed chat message. */
class QueueChatMessagePush implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(public readonly int $recipientId, public readonly int $senderId, public readonly int $messageId)
    {
        $this->onQueue('push');
    }

    public function handle(PushAudience $audience): void
    {
        if (! (bool) config('services.nearby_teacher.firebase_messaging_enabled')) {
            return;
        }

        $message = DB::table('messages as m')
            ->join('users as sender', 'sender.id', '=', 'm.sender_id')
            ->join('conversations as c', 'c.id', '=', 'm.conversation_id')
            ->where('m.id', $this->messageId)->where('m.sender_id', $this->senderId)
            ->whereNull('m.deleted_at')
            ->where(fn ($query) => $query
                ->where(fn ($pair) => $pair->where('c.learner_id', $this->senderId)->where('c.provider_id', $this->recipientId))
                ->orWhere(fn ($pair) => $pair->where('c.provider_id', $this->senderId)->where('c.learner_id', $this->recipientId)))
            ->first(['m.body', 'sender.full_name']);
        if ($message === null) {
            return;
        }
        $title = mb_substr(trim((string) $message->full_name), 0, 120) ?: 'New message';
        $body = preg_replace('/\s+/u', ' ', trim((string) $message->body)) ?: 'You have a new message.';
        $body = mb_strlen($body) > 200 ? mb_substr($body, 0, 199).'…' : $body;

        $filters = ['user_id' => $this->recipientId];
        $recipientCount = $audience->query('user', $filters)->count();
        if ($recipientCount === 0) {
            return;
        }

        DB::transaction(function () use ($filters, $recipientCount, $title, $body): void {
            $now = now();
            $campaignId = DB::table('push_campaigns')->insertGetId([
                'title' => $title,
                'body' => $body,
                'data' => json_encode(['type' => 'chat_message'], JSON_THROW_ON_ERROR),
                'target_type' => 'user',
                'target_filters' => json_encode($filters, JSON_THROW_ON_ERROR),
                'recipient_count' => $recipientCount,
                'status' => 'queued',
                'queued_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            app(BusinessActivityRecorder::class)->record('push.campaign_queued', $campaignId, $this->senderId,
                relatedUserId: $this->recipientId,
                after: ['target_type' => 'user', 'recipient_count' => $recipientCount,
                    'title_length' => mb_strlen($title), 'body_length' => mb_strlen($body)]);
            DB::afterCommit(static fn () => SendPushCampaign::dispatch($campaignId)->onQueue('push'));
        });
    }
}
