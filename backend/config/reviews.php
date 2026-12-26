<?php

// NFC & AI Google Reviews. Values here are only the starting point: the platform admin changes them in
// Admin > NFC & AI Reviews > Settings (table review_settings), which wins over this file.
$int = fn ($v) => ($v === null || $v === '') ? null : max(0, (int) $v);
$label = fn (string $key, string $en, string $mr, string $hi) => compact('key', 'en', 'mr', 'hi');

$service = $label('service', 'Service', 'सेवा', 'सेवा');
$clean = $label('cleanliness', 'Cleanliness', 'स्वच्छता', 'साफ़-सफ़ाई');
$price = $label('pricing', 'Pricing', 'किंमत', 'कीमत');
$wait = $label('waiting', 'Waiting time', 'प्रतीक्षा वेळ', 'इंतज़ार का समय');
$ambience = $label('ambience', 'Ambience', 'वातावरण', 'माहौल');
$food = $label('food', 'Food quality', 'जेवणाची चव', 'खाने की गुणवत्ता');
$staff = $label('staff', 'Staff', 'कर्मचारी', 'स्टाफ़');

return [
    // The address written on NFC cards and inside every QR code. Falls back to FRONTEND_URL, then APP_URL.
    'public_url' => rtrim((string) (env('REVIEW_PUBLIC_URL') ?: env('FRONTEND_URL') ?: env('APP_URL', 'http://localhost:5173')), '/'),

    // Master switch in .env: false stops AI whatever the admin panel says. NFC cards and QR codes keep working.
    'ai_master_switch' => filter_var(env('AI_REVIEW_ENABLED', true), FILTER_VALIDATE_BOOL),

    'providers' => [
        'gemini' => ['name' => 'Google Gemini', 'driver' => 'gemini', 'base_url' => 'https://generativelanguage.googleapis.com/v1beta', 'key' => env('GEMINI_API_KEY'), 'model' => env('GEMINI_MODEL')],
        'openai' => ['name' => 'OpenAI', 'driver' => 'openai', 'base_url' => 'https://api.openai.com/v1', 'key' => env('OPENAI_API_KEY'), 'model' => env('OPENAI_MODEL')],
        'openrouter' => ['name' => 'OpenRouter', 'driver' => 'openai', 'base_url' => 'https://openrouter.ai/api/v1', 'key' => env('OPENROUTER_API_KEY'), 'model' => env('OPENROUTER_MODEL')],
    ],

    'defaults' => [
        'search_radius_m' => 300,
        'max_accuracy_m' => 200,          // a worse GPS fix than this: the customer is asked to search by name
        'expired_policy' => 'basic',      // basic = page + Google button stay after the subscription ends (no AI); block = page is closed
        'ai_enabled' => true,             // emergency switch
        'ai_provider' => env('AI_PROVIDER', 'gemini'),
        'ai_failover' => false,           // try the other approved providers when the main one fails
        'global_daily' => $int(env('AI_DAILY_LIMIT')),      // null = no limit set in ABill
        'global_monthly' => $int(env('AI_MONTHLY_LIMIT')),
        'business_daily' => 30,
        'business_monthly' => 500,
        'max_input_chars' => 600,
        'max_output_tokens' => 600,
        'timeout_s' => 15,
        'warn_at' => [80, 90, 100],
        'business_types' => [
            $label('restaurant', 'Restaurant', 'रेस्टॉरंट', 'रेस्टोरेंट') + ['aspects' => [$food, $service, $clean, $ambience, $price, $wait]],
            $label('cafe', 'Café', 'कॅफे', 'कैफ़े') + ['aspects' => [$food, $service, $clean, $ambience, $price, $wait]],
            $label('hotel', 'Hotel', 'हॉटेल', 'होटल') + ['aspects' => [$label('room', 'Room', 'खोली', 'कमरा'), $service, $clean, $food, $label('location', 'Location', 'ठिकाण', 'जगह'), $price]],
            $label('shop', 'Shop', 'दुकान', 'दुकान') + ['aspects' => [$label('quality', 'Product quality', 'वस्तूंची गुणवत्ता', 'सामान की गुणवत्ता'), $label('variety', 'Variety', 'विविधता', 'विविधता'), $staff, $price, $wait]],
            $label('other', 'Business', 'व्यवसाय', 'व्यवसाय') + ['aspects' => [$service, $staff, $label('quality', 'Quality', 'गुणवत्ता', 'गुणवत्ता'), $clean, $price, $wait]],
        ],
    ],

    // Abuse protection of the public AI button
    'session_ttl_min' => 120,
    'session_generations' => 3,
    'pow_bits' => (int) env('REVIEW_POW_BITS', 12), // small puzzle the phone solves in the background before the first AI draft

    'features' => ['google_review', 'nfc_card', 'ai_assistant', 'advanced_analytics', 'extra_cards'],
];
