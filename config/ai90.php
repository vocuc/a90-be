<?php

return [

    // Disk lưu ảnh: "s3" trên production, "media" (local) khi phát triển.
    'media_disk' => env('MEDIA_DISK', 's3'),

    // Thời hạn của signed URL trả về cho frontend.
    'signed_url_ttl_minutes' => (int) env('SIGNED_URL_TTL_MINUTES', 15),

    // Giá trị mặc định cho bảng settings (admin sửa được trong DB).
    'defaults' => [
        'generation.default_max_outputs' => 5,
        'generation.max_outputs_limit' => 10,
        'generation.input_max_size_kb' => 10240,
        // Số nguyên liệu ẩn (trường hidden_image) tối đa của một Creative.
        'generation.max_hidden_images' => 5,
    ],

    'generation' => [
        // Ảnh chưa worker nào nhận thì chờ mãi (không tự thất bại); người dùng tự hủy ở trang lô.
        // Số request tạo ảnh tối đa mỗi phút cho mỗi user (10 -> 30, 2026-12-02).
        'rate_limit_per_minute' => (int) env('GENERATION_RATE_LIMIT_PER_MINUTE', 30),
    ],

    // Số request API tối đa mỗi phút cho mỗi user / IP (throttle:api; 120 -> 600, 2026-12-02: worker + skill gọi nhiều).
    'api_rate_limit_per_minute' => (int) env('API_RATE_LIMIT_PER_MINUTE', 600),

    // Tài khoản admin do AdminSeeder tạo.
    'admin' => [
        'name' => env('ADMIN_NAME', 'Admin'),
        'email' => env('ADMIN_EMAIL', 'admin@a90.local'),
        'password' => env('ADMIN_PASSWORD'),
    ],

    'social' => [
        // Công tắc tổng của "AI viết nội dung" (Claude API, note/ai-viet-noi-dung-bai-dang.txt ở repo frontend).
        // Bật: người dùng thấy công tắc khi tạo bài và nút "Viết lại bằng AI". Tắt: chỉ tự nhập.
        // TIKTOK_AI_CONTENT: tên cũ, vẫn đọc để không phải sửa .env đang chạy.
        'ai_content' => (bool) env('SOCIAL_AI_CONTENT', env('TIKTOK_AI_CONTENT', false)),
        // AI chọn tối đa số hashtag này (AI viết nội dung bài tạo tay: chỉ trong kho hashtag của kênh). 4 + mã bài "#BM<id>" = 5, mức tối đa của TikTok.
        'ai_max_hashtags' => 4,
        // Lệnh /lap-ke-hoach tự viết hashtag theo từng bài, KHÔNG lọc theo kho của kênh (người dùng chốt 2026-12-24); chỉ bỏ
        // hashtag chung chung (đúng tên) và hashtag có ý bán hàng (chứa chữ). So theo slug: không dấu, chữ thường.
        'plan_blocked_hashtags' => ['phoido', 'phoidodep', 'ootd', 'outfit', 'fashion', 'thoitrangnu', 'outfitmuadong', 'giaytrend', 'giayhot'],
        'plan_blocked_hashtag_words' => ['sale', 'muasam', 'giare', 'freeship', 'khuyenmai', 'uudai'],
        // Số ảnh đầu của bài (ảnh bìa trước) gửi cho AI xem.
        'ai_max_images' => 4,
        // Bài kẹt ở bước AI viết nội dung quá số phút này (social:sweep) thì dùng nội dung mặc định và hoàn phí.
        'ai_stuck_minutes' => 30,
    ],

    'auth' => [
        'token_ttl_days' => 30,
    ],

    'worker' => [
        // Worker phải trả kết quả trong thời gian này, quá hạn thì job được giao lại cho worker khác.
        'lease_minutes' => 15,
        // Số lần giao job tối đa; quá số lần này thì ảnh thất bại.
        'max_attempts' => 3,
        // Dung lượng ảnh kết quả tối đa worker được gửi lên (KB).
        'output_max_size_kb' => 20480,
    ],

];
