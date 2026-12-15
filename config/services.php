<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    // Đăng nhập bằng Google: OAuth Client ID (loại Web application), nhiều ID cách nhau bằng dấu phẩy
    'google' => [
        'client_ids' => array_values(array_filter(array_map('trim', explode(',', (string) env('GOOGLE_CLIENT_ID', ''))))),
    ],

    // Tạo đơn GHN: token + ShopId do từng shop tự nhập. Staging: https://dev-online-gateway.ghn.vn
    'ghn' => [
        'base_url' => rtrim(env('GHN_BASE_URL', 'https://online-gateway.ghn.vn'), '/').'/shiip/public-api',
        'timeout' => 15,
        // Danh mục tỉnh / quận / phường ít đổi
        'catalog_cache_hours' => 24,
    ],

    // AI đọc ảnh chat để tạo đơn vận chuyển, AI viết nội dung bài đăng: gọi thẳng Claude API, không qua worker
    'anthropic' => [
        'api_key' => env('ANTHROPIC_API_KEY'),
        'shipping_model' => env('ANTHROPIC_SHIPPING_MODEL', 'claude-haiku-5-5'),
        // Tra địa chỉ khó (có tìm kiếm web)
        'shipping_address_model' => env('ANTHROPIC_SHIPPING_ADDRESS_MODEL', 'claude-haiku-5-5'),
        // Model mạnh hơn, chỉ gọi khi model trên để trống phường
        'shipping_address_strong_model' => env('ANTHROPIC_SHIPPING_ADDRESS_STRONG_MODEL', 'claude-sonnet-5-5'),
        // AI viết tiêu đề / nội dung / hashtag bài đăng
        'social_model' => env('ANTHROPIC_SOCIAL_MODEL', 'claude-haiku-5-5'),
        'timeout' => 60,
    ],

    // Đọc số liệu bài TikTok theo kênh (a90-fe note/test-san-pham-moi.txt). redirect_uri: trang frontend nhận code + state,
    // khớp chính xác Redirect URI trên TikTok Developer Portal. Máy thật dùng key app CHÍNH (key sandbox bắt đầu bằng "sb").
    'tiktok' => [
        'client_key' => env('TIKTOK_CLIENT_KEY'),
        'client_secret' => env('TIKTOK_CLIENT_SECRET'),
        'redirect_uri' => env('TIKTOK_REDIRECT_URI', 'https://a51.vn/mxh/tiktok/author'),
        'scopes' => 'user.info.basic,video.list',
        // Theo dõi mỗi bài bấy nhiêu ngày kể từ lúc đăng: mỗi ngày đọc lại số liệu các bài còn trong hạn
        'stats_days' => max(1, (int) env('TIKTOK_STATS_DAYS', 15)),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
