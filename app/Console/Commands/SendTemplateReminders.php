<?php

namespace App\Console\Commands;

use App\Services\ChatBlocking;
use App\Services\NearbyNotificationMatches;
use App\Services\NotificationContext;
use App\Services\ProfileEditor;
use App\Services\TemplatePush;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class SendTemplateReminders extends Command
{
    protected $signature = 'notifications:send-reminders';
    protected $description = 'Queue eligible spreadsheet reminders once for each eligibility period';

    public function handle(TemplatePush $push, NearbyNotificationMatches $matches): int
    {
        if (! config('services.nearby_teacher.firebase_messaging_enabled')) { return self::SUCCESS; }
        DB::table('users')->whereNull('suspended_at')->whereNull('deactivated_at')->where('is_admin', false)
            ->whereNotNull('phone_verified_at')->orderBy('id')->chunkById(100, function ($users) use ($push, $matches): void {
                foreach ($users as $user) {
                    $state = DB::table('notification_states')->where('user_id', $user->id)->first();
                    // No backfilled guesses for activity before this feature was enabled.
                    if ($state === null) { continue; }
                    $subject = $state->subject_id ? DB::table('subjects')->where('id', $state->subject_id)->value('name') : 'tuition';
                    $created = Carbon::parse($user->registration_submitted_at ?? $user->created_at);
                    $inactive = $state->last_active_at !== null && Carbon::parse($state->last_active_at)->lte(now()->subDays(30));
                    $send = fn ($id, $title, $body, $screen, $key, $data = []) => $push->send((int) $user->id, $id, $title, $body, $screen, $data, $id.':'.$user->id.':'.$key);
                    if (in_array($user->account_type, ['teacher', 'institute'], true)) {
                        $profile = DB::table(ProfileEditor::table($user->account_type))->where('user_id', $user->id)->first();
                        if ($profile === null) { continue; }
                        $missing = ProfileEditor::missingFields($profile, $user->account_type, ProfileEditor::subjects($user->id, $user->account_type)->isNotEmpty());
                        if ($created->lte(now()->subDay()) && $missing !== []) {
                            $total = $user->account_type === 'teacher' ? 6 : 7;
                            $percent = (int) floor(100 * ($total - count($missing)) / $total);
                            $send('D01-N', 'Your profile is '.$percent.'% complete', 'Add '.implode(', ', $missing).' to get more enquiries.', 'edit_profile', 'registration');
                        }
                        $published = DB::table('business_activity')->where('event', $user->account_type.'.profile_published')->where('actor_user_id', $user->id)->min('created_at');
                        if ($published && Carbon::parse($published)->lte(now()->subDays(3)) && (int) $user->referral_points === 0) {
                            $send('D02-N', 'Move up in search 🚀', 'Share your profile to earn referral points when someone joins using your referral code.', 'share_profile', 'publication');
                        }
                        if ($inactive) {
                            $subjects = ProfileEditor::subjects($user->id, $user->account_type);
                            $primary = $subjects->first();
                            if ($primary && filled($profile->city_id ?? null)) {
                                $count = DB::table('search_analytics')->where('subject_id', $primary->id)->where('created_at', '>=', now()->subDays(30))
                                    ->where('city_id', $profile->city_id)->count();
                                if ($count > 0) { $send('D03-N', 'Students are searching near you 📈', $count.' searches for '.$primary->name.' near you this month. Update your profile.', 'my_profile', $state->last_active_at); }
                            }
                        }
                    } elseif (in_array($user->account_type, ['learner', 'student'], true)) {
                        if ($created->lte(now()->subDays(2)) && $state->last_search_at === null && $created->gte(Carbon::parse($state->created_at)->subMinutes(5))) {
                            $send('D05-N', 'Your '.$subject.' teacher may be near 📍', 'See '.$subject.' teachers within 1, 2, 3, 5, 7 or 14 km in 30 seconds.', 'search', 'registration');
                        }
                        if ($state->last_search_at && Carbon::parse($state->last_search_at)->lte(now()->subDay())) {
                            $contacted = DB::table('messages')->where('sender_id', $user->id)->where('created_at', '>=', $state->last_search_at)->exists()
                                || DB::table('conversations')->where('learner_id', $user->id)->where('created_at', '>=', $state->last_search_at)->exists()
                                || DB::table('phone_reveals')->where('viewer_id', $user->id)->where('revealed_at', '>=', $state->last_search_at)->exists();
                            if (! $contacted && $matches->eligible($state)) {
                                $count = 0;
                                $matches->teachers($state)->orderBy('p.id')->chunkById(200, function ($teachers) use ($matches, $state, &$count): void {
                                    foreach ($teachers as $teacher) { if ($matches->within($state, $teacher)) { $count++; } }
                                }, 'p.id', 'id');
                                if ($count > 0) { $send('D06-N', 'Still looking for a '.$subject.' teacher?', $count." teachers are near you. Contact one today; it's free.", 'search_results', $state->last_search_at, ['subject_id' => $state->subject_id]); }
                            }
                        }
                        if ($inactive && ($count = $matches->newCount($state)) > 0) {
                            $send('D07-N', $count.' new teachers near you 👩‍🏫', 'Take a look. The right teacher could be just around the corner.', 'search', $state->last_active_at);
                        }
                    }
                }
            });
        $this->unanswered($push);
        return self::SUCCESS;
    }

    private function unanswered(TemplatePush $push): void
    {
        DB::table('conversations')->orderBy('id')->chunkById(100, function ($rows) use ($push): void {
            foreach ($rows as $c) {
                $student = DB::table('users')->where('id', $c->learner_id)->first(['full_name', 'account_type', 'suspended_at', 'deactivated_at']);
                if (! in_array($student?->account_type, ['learner', 'student'], true) || $student->suspended_at || $student->deactivated_at) { continue; }
                if (app(ChatBlocking::class)->blocked($c->learner_id, $c->provider_id)) { continue; }
                $last = DB::table('messages')->where('conversation_id', $c->id)->whereNull('deleted_at')->orderByDesc('id')->first(['id', 'sender_id', 'created_at']);
                $last ??= (object) ['id' => 0, 'sender_id' => $c->learner_id, 'created_at' => $c->created_at];
                if ($last->sender_id !== $c->learner_id || Carbon::parse($last->created_at)->gt(now()->subDay())) { continue; }
                $subject = app(NotificationContext::class)->conversation($c->id)['subject'];
                $push->send((int) $c->provider_id, 'D04-N', $student->full_name.' is waiting ⏳', 'Reply to their '.$subject.' enquiry before they choose another teacher.',
                    'enquiry', ['conversation_id' => $c->id], 'D04:'.$c->id.':'.$last->id);
            }
        });
    }
}
