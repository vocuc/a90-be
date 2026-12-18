<?php

use Illuminate\Support\Facades\Schedule;

// Giao lại job worker giữ quá hạn, đánh dấu thất bại ảnh chờ quá lâu.
Schedule::command('generations:sweep-stuck')->everyMinute()->withoutOverlapping();
// Bài đăng kẹt ở bước tạo nội dung (AI viết quá lâu).
Schedule::command('social:sweep')->everyMinute()->withoutOverlapping();
// Số liệu TikTok: mỗi kênh đọc 1 lần / ngày; chạy mỗi giờ để kênh lỗi mạng được đọc lại trong ngày.
Schedule::command('tiktok:sync-stats')->hourly()->withoutOverlapping();
// Đơn GHN: shop không bấm cập nhật thì 2 giờ tự cập nhật 1 lần; chạy mỗi 5 phút để tính đúng 2 giờ từ lần cập nhật cuối của từng shop.
Schedule::command('shipping:sync-statuses')->everyFiveMinutes()->withoutOverlapping(30);
