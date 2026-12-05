<?php

namespace App\Jobs;

use App\Services\ChatBlocking;
use App\Services\NotificationContext;
use App\Services\PushAudience;
use App\Services\TemplatePush;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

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
        $message = DB::table('messages as m')->join('users as u', 'u.id', '=', 'm.sender_id')
            ->join('conversations as c', 'c.id', '=', 'm.conversation_id')
            ->where('m.id', $this->messageId)->where('m.sender_id', $this->senderId)
            ->whereNull('m.deleted_at')->whereNull('m.read_at')->whereNull('u.suspended_at')->whereNull('u.deactivated_at')
            ->where(fn ($q) => $q->where(fn ($p) => $p->where('c.learner_id', $this->senderId)->where('c.provider_id', $this->recipientId))
                ->orWhere(fn ($p) => $p->where('c.provider_id', $this->senderId)->where('c.learner_id', $this->recipientId)))
            ->first(['m.id', 'm.conversation_id', 'm.created_at', 'u.full_name', 'u.account_type']);
        if ($message === null || app(ChatBlocking::class)->blocked($this->senderId, $this->recipientId)) {
            return;
        }
        $student = in_array($message->account_type, ['learner', 'student'], true);
        $first = ! DB::table('messages')->where('conversation_id', $message->conversation_id)
            ->where('sender_id', $this->senderId)->where('id', '<', $message->id)->exists();
        if ($student && $first) {
            // A05 is already queued by the enquiry trigger.
            return;
        }
        $subject = app(NotificationContext::class)->conversation((int) $message->conversation_id)['subject'];
        $recipientRole = DB::table('users')->where('id', $this->recipientId)->value('account_type');
        $firstReply = ! $student && $first && in_array($recipientRole, ['learner', 'student'], true);
        $template = $firstReply ? 'A07-N' : ($student ? 'A11-N' : 'A12-N');
        $title = $firstReply ? $message->full_name.' replied 💬' : 'New message from '.$message->full_name.' 💬';
        $body = $firstReply ? 'Tap to read their reply about '.$subject.' classes.'
            : ($student ? 'About ' : 'About your ').$subject.' classes. Tap to read and reply.';
        DB::transaction(function () use ($message, $template, $title, $body): void {
            DB::table('users')->where('id', $this->recipientId)->lockForUpdate()->first(['id']);
            if (DB::table('notification_dispatches')->where('user_id', $this->recipientId)
                ->where('dedupe_key', 'like', 'chat:'.$this->recipientId.':'.$message->conversation_id.':%')
                ->where('created_at', '>', now()->subMinutes(2))->exists()) {
                return;
            }
            app(TemplatePush::class)->send($this->recipientId, $template, $title, $body, 'chat',
                ['type' => 'chat_message', 'conversation_id' => $message->conversation_id],
                'chat:'.$this->recipientId.':'.$message->conversation_id.':'.$message->id);
        });
    }
}
