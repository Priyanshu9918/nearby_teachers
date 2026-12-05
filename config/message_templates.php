<?php

return [
    'whatsapp_enabled' => env('WHATSAPP_NOTIFICATIONS_ENABLED', false),
    'whatsapp' => [
        'A02-W' => env('WHATSAPP_WELCOME_TEMPLATE'),
        'A03-W' => env('WHATSAPP_TEACHER_LIVE_TEMPLATE'),
        'A04-W' => env('WHATSAPP_INSTITUTE_LIVE_TEMPLATE'),
        'A05-W' => env('WHATSAPP_ENQUIRY_TEMPLATE'),
        'A07-W' => env('WHATSAPP_REPLY_TEMPLATE'),
        'A08-W' => env('WHATSAPP_POINTS_TEMPLATE'),
    ],
];
