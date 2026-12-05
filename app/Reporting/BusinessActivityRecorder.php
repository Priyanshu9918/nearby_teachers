<?php

namespace App\Reporting;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

final class BusinessActivityRecorder
{
    // Each event explicitly owns its snapshot contract. No raw request/user arrays.
    private const EVENTS = [
        'notification.preferences_updated' => ['user', ['marketing_email']],
        'notification.search_saved' => ['user', ['subject_id', 'result_count', 'has_coordinates']],
        'notification.dispatched' => ['user', ['template_id', 'channel']],
        'conversation.context_saved' => ['conversation', ['subject_id', 'has_area']],
        'location.translation_changed' => ['location_translation', ['name', 'location_type', 'location_id', 'language']],
        'location.city_country_assigned' => ['city', ['country_id', 'state_id', 'name']],
        'location.city_registered' => ['city', ['country_id', 'state_id', 'name']],
        'location.district_registered' => ['district', ['country_id', 'state_id', 'city_id', 'name']],
        'location.subDistrict_registered' => ['sub_district', ['country_id', 'state_id', 'city_id', 'district_id', 'name']],
        'location.locality_registered' => ['locality', ['country_id', 'state_id', 'district_id', 'city_id', 'name']],
        'teacher.location_identity_changed' => ['teacher_profile', ['country_id', 'state_id', 'city_id', 'district_id', 'sub_district_id', 'locality_id']],
        'institute.location_identity_changed' => ['institute_profile', ['country_id', 'state_id', 'city_id', 'district_id', 'sub_district_id', 'locality_id']],
        'teacher.primary_subject_changed' => ['teacher_profile', ['primary_subject_id']],
        'teacher.share_url_changed' => ['teacher_profile', ['subject_profile_slug']],
        'support_ticket.screenshot_attached' => ['support_ticket', ['has_screenshot']],
        'course_request.submitted' => ['custom_subject_request', ['status']],
        'course_request.cancelled' => ['custom_subject_request', ['status']],
        'course_request.reviewed' => ['custom_subject_request', ['status', 'subject_id']],
        'provider.avatar_removed' => ['user', ['avatar_status', 'has_photo']],
        'provider.avatar_auto_published' => ['user', ['avatar_status']],
        'teacher.youtube_link_updated' => ['teacher_profile', ['has_link']],
        'institute.youtube_link_updated' => ['institute_profile', ['has_link']],
        'teacher.registration_listing_details_saved' => ['teacher_profile', ['changed_fields']],
        'institute.registration_listing_details_saved' => ['institute_profile', ['changed_fields']],
        'provider.custom_subjects_selected' => ['user', ['subject_ids']],
        'subject.other_created' => ['subject', ['domain_id', 'name']],
        'teacher.seo_state_changed' => ['teacher_profile', ['status', 'public_page_slug', 'country', 'city_slug', 'language', 'subject_ids', 'online']],
        'institute.seo_state_changed' => ['institute_profile', ['status', 'public_page_slug', 'country', 'city_slug', 'subject_ids', 'online']],
        'seo.route_configured' => ['seo_subject_route', ['subject_id', 'country', 'language', 'display_name', 'city_slug', 'online_slug', 'enabled']],
        'seo.page_registered' => ['seo_page', ['path', 'country', 'language', 'kind', 'subject_id']],
        'seo.page_updated' => ['seo_page', ['path']],
        'seo.page_pruned' => ['seo_page', ['path', 'reason']],
        'seo.location_page_pruned' => ['seo_location_page', ['path', 'reason']],
        'seo.location_page_updated' => ['seo_location_page', ['path']],
        'seo.location_page_registered' => ['seo_location_page', ['path', 'country', 'language', 'kind', 'subject_id']],
        'institute.onboarding_subjects_updated' => ['institute_profile', ['subject_ids']],
        'institute.address_updated' => ['institute_profile', ['changed_fields']],
        'institute.location_updated' => ['institute_profile', ['has_coordinates', 'geocoding_status']],
        'teacher.address_updated' => ['teacher_profile', ['changed_fields']],
        'teacher.location_updated' => ['teacher_profile', ['has_coordinates', 'geocoding_status']],
        'teacher.pages_published' => ['teacher_profile', ['seo_slug', 'public_profile_slug', 'subject_ids', 'city', 'state', 'country']],
        'teacher.pages_updated' => ['teacher_profile', ['seo_slug', 'public_profile_slug', 'subject_ids', 'city', 'state', 'country']],
        'institute.profile_draft_saved' => ['institute_profile', ['step', 'completed_steps', 'next_step']],
        'institute.profile_step_updated' => ['institute_profile', ['step', 'changed_fields']],
        'institute.profile_published' => ['institute_profile', ['status', 'terms_accepted', 'profile_complete']],
        'institute.avatar_submitted' => ['user', ['avatar_status']],
        'avatar.reviewed' => ['user', ['avatar_status']],
        'teacher.profile_draft_saved' => ['teacher_profile', ['step', 'completed_steps', 'next_step']],
        'teacher.profile_step_updated' => ['teacher_profile', ['step', 'changed_fields']],
        'teacher.profile_published' => ['teacher_profile', ['status', 'terms_accepted', 'profile_complete']],
        'teacher.avatar_submitted' => ['user', ['avatar_status']],
        'learner.profile_updated' => ['user', ['changed_fields']],
        'learner.avatar_submitted' => ['user', ['avatar_status']],
        'auth.logged_out' => ['user', ['auth_version', 'scope']],
        'auth.password_reset' => ['user', ['auth_version']],
        'user.deactivated' => ['user', ['deactivated']],
        'user.reactivated' => ['user', ['deactivated']],
        'user.blocked' => ['user', ['blocked']],
        'user.unblocked' => ['user', ['blocked']],
        'user.suspended' => ['user', ['suspended', 'reason_set']],
        'user.unsuspended' => ['user', ['suspended', 'reason_set']],
        'user.suspension_reason_changed' => ['user', ['reason_set', 'reason_changed']],
        'institute.bsl_search_changed' => ['institute_profile', ['is_bsl']],
        'institute.bsl_subjects_removed' => ['institute_profile', ['subject_ids']],
        'institute.bsl_subjects_assigned' => ['institute_profile', ['subject_ids']],
        'institute.bsl_verified_changed' => ['institute_profile', ['is_bsl_official']],
        'safety_report.submitted' => ['report', ['target_type', 'reason_category', 'status', 'has_screenshot', 'has_evidence_link']],
        'safety_report.status_changed' => ['report', ['status']],
        'support_ticket.submitted' => ['support_ticket', ['status']],
        'support_ticket.status_changed' => ['support_ticket', ['status']],
        'support.contact_details_updated' => ['support_contact_settings', ['changed_fields']],
        // Version 1 submission history excludes contact details; no follow-up/decision workflow exists yet.
        'franchise_enquiry.submitted' => ['franchise_enquiry', ['status']],
        'teaching_job_application.submitted' => ['teaching_job_application', ['status', 'course_ids', 'custom_request_ids', 'expected_salary', 'currency', 'salary_period']],
        // Form submission and completion are distinct; learners complete after DOB and required parent approval.
        'registration.submitted' => ['user', ['account_type', 'preferred_language', 'registered_language', 'registration_submitted_at']],
        'registration.completed' => ['user', ['account_type', 'profile_completed_at']],
        'user.registration_points_granted' => ['user', ['referral_points', 'point_delta']],
        'referral.recorded' => ['referral', ['point_delta']],
        'referral.redeemer_credited' => ['referral', ['point_delta']],
        'referral.clicked' => ['referral_click', ['point_delta']],
        'referral.joined' => ['referral', ['source']],
        // Age history stores flags, never birth dates, guardian contacts or consent tokens.
        'parental_consent.requested' => ['user', ['status']],
        'parental_consent.decided' => ['user', ['status']],
        'onboarding.age_verified' => ['user', ['age_verified', 'is_minor']],
        'identity.phone_verified' => ['user', ['verified', 'phone_changed']],
        'identity.google_linked' => ['user', ['linked']],
        'otp.delivery_result' => ['otp_delivery', ['channel', 'provider', 'status']],
        'booking.created' => ['booking', ['status', 'mode', 'requested_time', 'price']],
        'booking.status_changed' => ['booking', ['status']],
        'message.created' => ['message', ['conversation_id']],
        'message.replied' => ['message', ['conversation_id', 'reply_to_id']],
        'message.delivered' => ['message', ['conversation_id', 'delivered_at']],
        'message.read' => ['message', ['conversation_id', 'read_at']],
        'message.edited' => ['message', ['conversation_id', 'revision', 'edited_at']],
        'message.deleted' => ['message', ['conversation_id', 'revision', 'deleted_at']],
        'message.reaction_changed' => ['message_reaction', ['conversation_id', 'message_id', 'reaction']],
        'comment.like_changed' => ['comment', ['liked']],
        'feed.comment_created' => ['comment', ['post_id', 'parent_comment_id']],
        'post.like_changed' => ['post', ['liked']],
        'push.device_registered' => ['push_device', ['platform', 'has_location', 'location_changed', 'location_source']],
        'push.device_unregistered' => ['push_device', ['platform']],
        'push.device_fid_invalidated' => ['push_device', ['reason']],
        'push.campaign_queued' => ['push_campaign', ['target_type', 'recipient_count', 'title_length', 'body_length']],
        'push.delivery_result' => ['push_delivery', ['status', 'error_code', 'attempt_count']],
        'push.campaign_completed' => ['push_campaign', ['status', 'accepted_count', 'failed_count']],
    ];

    public function record(string $event, string|int $entityId, string|int|null $actorUserId, string|int|null $relatedUserId = null, array $before = [], array $after = []): int
    {
        if (! isset(self::EVENTS[$event])) {
            throw new InvalidArgumentException('Unknown business activity event.');
        }
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Record business activity inside the source mutation transaction.');
        }
        [$entityType, $allowed] = self::EVENTS[$event];
        $unexpected = array_diff(array_unique(array_merge(array_keys($before), array_keys($after))), $allowed);
        if ($unexpected !== []) {
            throw new InvalidArgumentException('Business activity contains undeclared snapshot fields.');
        }

        return DB::table('business_activity')->insertGetId(['event' => $event, 'entity_type' => $entityType, 'entity_id' => $entityId,
            'actor_user_id' => $actorUserId, 'related_user_id' => $relatedUserId, 'version' => 1,
            'before_data' => json_encode($before, JSON_THROW_ON_ERROR),
            'after_data' => json_encode($after, JSON_THROW_ON_ERROR), 'created_at' => now(),
        ]);
    }
}
