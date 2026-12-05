<?php

return [
    'notification_states' => ['id' => 'notification_states', 'user_id' => 'users'],
    'notification_dispatches' => ['id' => 'notification_dispatches', 'user_id' => 'users', 'campaign_id' => 'push_campaigns'],
    'custom_subject_requests' => [
        'id' => 'custom_subject_requests',
        'user_id' => 'users',
    ],
    'teaching_job_applications' => [
        'id' => 'teaching_job_applications',
        'user_id' => 'users',
    ],
    'teaching_job_application_courses' => [
        'id' => 'teaching_job_application_courses',
        'application_id' => 'teaching_job_applications',
        'user_id' => 'users',
        'custom_request_id' => 'custom_subject_requests',
    ],
    'users' => [
        'id' => 'users',
        'suspended_by' => 'users',
    ],
    'user_auth_sessions' => [
        'id' => 'user_auth_sessions',
        'user_id' => 'users',
    ],
    'otp_codes' => [
        'id' => 'otp_codes',
        'google_user_id' => 'users',
    ],
    'teacher_profiles' => [
        'id' => 'teacher_profiles',
        'user_id' => 'users',
    ],
    'institute_profiles' => [
        'id' => 'institute_profiles',
        'user_id' => 'users',
    ],
    'profile_subjects' => [
        'profile_id' => 'users',
    ],
    'conversations' => [
        'id' => 'conversations',
        'learner_id' => 'users',
        'provider_id' => 'users',
    ],
    'messages' => [
        'id' => 'messages',
        'conversation_id' => 'conversations',
        'sender_id' => 'users',
        'reply_to_id' => 'messages',
    ],
    'admin_message_access_log' => [
        'id' => 'admin_message_access_log',
        'admin_id' => 'users',
        'conversation_id' => 'conversations',
    ],
    'bookings' => [
        'id' => 'bookings',
        'learner_id' => 'users',
        'provider_id' => 'users',
    ],
    'admin_booking_access_log' => [
        'id' => 'admin_booking_access_log',
        'admin_id' => 'users',
    ],
    'reviews' => [
        'id' => 'reviews',
        'booking_id' => 'bookings',
        'learner_id' => 'users',
        'provider_id' => 'users',
    ],
    'posts' => [
        'id' => 'posts',
        'author_id' => 'users',
    ],
    'post_likes' => [
        'id' => 'post_likes',
        'post_id' => 'posts',
        'user_id' => 'users',
    ],
    'post_comments' => [
        'id' => 'post_comments',
        'post_id' => 'posts',
        'user_id' => 'users',
        'parent_comment_id' => 'post_comments',
    ],
    'page_views' => [
        'id' => 'page_views',
    ],
    'referrals' => [
        'id' => 'referrals',
        'referrer_id' => 'users',
        'referred_id' => 'users',
    ],
    'phone_reveals' => [
        'id' => 'phone_reveals',
        'viewer_id' => 'users',
        'profile_user_id' => 'users',
    ],
    'support_tickets' => [
        'id' => 'support_tickets',
        'user_id' => 'users',
    ],
    'suggestions' => [
        'id' => 'suggestions',
        'submitted_by' => 'users',
    ],
    'reports' => [
        'id' => 'reports',
        'reporter_id' => 'users',
        'target_id' => null,
    ],
    'blocks' => [
        'id' => 'blocks',
        'blocker_id' => 'users',
        'blocked_id' => 'users',
    ],
    'email_otp_codes' => [
        'id' => 'email_otp_codes',
        'user_id' => 'users',
    ],
    'auth_activity' => [
        'id' => 'auth_activity',
        'user_id' => 'users',
    ],
    'admin_report_access_log' => [
        'id' => 'admin_report_access_log',
        'record_id' => null,
    ],
    'business_activity' => [
        'id' => 'business_activity',
        'actor_user_id' => 'users',
        'related_user_id' => 'users',
        'entity_id' => null,
    ],
    'otp_delivery_attempts' => [
        'id' => 'otp_delivery_attempts',
        'otp_code_id' => 'otp_codes',
    ],
    'message_reactions' => [
        'id' => 'message_reactions',
        'message_id' => 'messages',
        'conversation_id' => 'conversations',
        'user_id' => 'users',
    ],
    'referral_clicks' => [
        'id' => 'referral_clicks',
        'referrer_id' => 'users',
    ],
    'push_devices' => [
        'id' => 'push_devices',
        'user_id' => 'users',
    ],
    'push_campaigns' => [
        'id' => 'push_campaigns',
    ],
    'push_deliveries' => [
        'id' => 'push_deliveries',
        'campaign_id' => 'push_campaigns',
        'device_id' => 'push_devices',
    ],
];
