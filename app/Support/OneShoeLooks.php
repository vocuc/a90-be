<?php

namespace App\Support;

/**
 * Nhãn của bài "1 đôi – nhiều cách phối" (one_shoe_many_styles, người dùng chốt 2026-12-11; a90-fe
 * note/xay-kenh-tiktok/bai-viet-mau/one_shoe_many_styles.txt): mỗi bài 1 TRỤC, mỗi ảnh outfit 1 nhãn = (chữ in lên ảnh,
 * hashtag OOTD để worker phối đồ tìm outfit). Chữ do lệnh lập kế hoạch viết (vd "Mùng 1: Đi chúc Tết" với tag tet),
 * hashtag PHẢI thuộc bảng của trục.
 */
class OneShoeLooks
{
    public const AXIS_STYLE = 'gu';

    public const AXIS_EVENT = 'su_kien';

    public const AXIS_ITEM = 'mon_do';

    /** Trục => [hashtag OOTD => nhãn gợi ý]. */
    public const AXES = [
        self::AXIS_STYLE => [
            'tieuthu' => 'Tiểu thư', 'sangchanh' => 'Sang chảnh', 'tretrung' => 'Trẻ trung', 'nangdong' => 'Năng động',
            'nutinh' => 'Nữ tính', 'sexy' => 'Sexy', 'streetstyle' => 'Cá tính', 'thanhlich' => 'Thanh lịch',
            'basic' => 'Basic', 'vintage' => 'Vintage', 'banhbeo' => 'Bánh bèo', 'preppy' => 'Preppy',
        ],
        // Tag sự kiện gắn hàng loạt lên OOTD 2026-12-11 (FlowKit tao-anh/phoi-do/tools/tag-su-kien)
        self::AXIS_EVENT => [
            'dilam' => 'Đi làm', 'henho' => 'Hẹn hò', 'dutiec' => 'Đi tiệc', 'dulich' => 'Du lịch',
            'dicafe' => 'Đi cafe', 'dichoi' => 'Đi chơi', 'dihoc' => 'Đi học', 'tet' => 'Ngày Tết',
        ],
        self::AXIS_ITEM => [
            'chanvaymini' => 'Với chân váy mini', 'quanshort' => 'Với quần short', 'dammini' => 'Với đầm mini',
            'quanongrong' => 'Với quần ống rộng', 'quanjean' => 'Với quần jean', 'chanvayxepli' => 'Với chân váy xếp ly',
            'aokhoac' => 'Với áo khoác', 'dambody' => 'Với đầm body', 'quanloe' => 'Với quần ống loe',
            'damdai' => 'Với đầm dài', 'chanvaydai' => 'Với chân váy dài',
        ],
    ];

    public const LOOKS_MIN = 3;

    public const LOOKS_MAX = 4;

    public static function axes(): array
    {
        return array_keys(self::AXES);
    }

    public static function tagsOf(string $axis): array
    {
        return array_keys(self::AXES[$axis] ?? []);
    }
}
