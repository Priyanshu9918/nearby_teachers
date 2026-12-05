<?php

namespace App\Jobs;

use App\Services\NearbyNotificationMatches;
use App\Services\TemplatePush;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

final class NotifyNearbyTeacher implements ShouldQueue
{
    use Queueable;

    public string $publishedAt;

    public function __construct(public int $teacherId)
    {
        $this->publishedAt = now()->toDateTimeString();
        $this->onQueue('push')->afterCommit();
    }

    public function handle(NearbyNotificationMatches $matches, TemplatePush $push): void
    {
        DB::table('notification_states')->whereNotNull('last_search_at')->where('last_search_at', '>=', now()->subDays(90))
            ->where('last_search_at', '<=', $this->publishedAt)->whereNotNull('subject_id')->orderBy('id')->chunkById(100, function ($states) use ($matches, $push): void {
                foreach ($states as $state) {
                    if (! $matches->eligible($state)) { continue; }
                    $teacher = $matches->teachers($state)->where('p.user_id', $this->teacherId)->first();
                    if ($teacher === null || ! $matches->within($state, $teacher)) { continue; }
                    $subject = DB::table('subjects')->where('id', $state->subject_id)->value('name');
                    $distance = round(NearbyNotificationMatches::distance($state->latitude, $state->longitude, $teacher->latitude, $teacher->longitude), 1);
                    $push->send((int) $state->user_id, 'A10-N', 'New '.$subject.' teacher near you 📍',
                        $teacher->full_name.' has joined '.$distance.' km away. Tap to see their profile.',
                        'teacher_profile', ['teacher_id' => $this->teacherId], 'A10:'.$state->user_id.':'.$this->teacherId);
                }
            });
    }
}
