<?php

namespace App\Support;

/** Dạng hook của bài (người dùng chốt 2026-12-17, a90-fe note/so-lieu-tiktok-studio.txt mục 6). KHÔNG đổi key đã lưu vào bài. */
final class HookTypes
{
    public const NAMES = [
        'hoi_dip' => 'Hỏi theo dịp',
        'danh_sach' => 'Danh sách',
        'cach_phoi' => 'Cách phối',
        'tim_kiem' => 'Đúng chữ người ta tìm',
        'hoi_y_kien' => 'Hỏi ý kiến',
        'khac' => 'Khác', // không khớp 5 dạng trên, không ép vào
    ];
}
