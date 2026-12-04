<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Chủ đề CỤ THỂ của SHOP, dùng chung mọi kênh (từ 2026-12-04; trước đó theo từng kênh) ("Đi chúc Tết", "Đi làm cả ngày không đau chân"), dùng chung mọi loại bài: tên + ghi chú (không
 * bắt buộc; từ 2026-11-22 thay bộ lọc tag). Lệnh lập kế hoạch đọc ghi chú rồi tự chọn tag lọc sản phẩm + viết hook; không
 * có ghi chú thì sáng tạo tự do theo tên. Worker lập chủ đề / chủ shop tạo ở trang Chủ đề, chủ shop sửa / tạm tắt được
 * (chung mọi kênh). Kiểm tra lặp REPEAT_DAYS tính riêng từng kênh. Bài đăng ghi topic_id để sau thống kê. a90-fe note/xay-kenh-tiktok/chu-de-va-tag-san-pham.txt mục 4.
 */
class ChannelTopic extends Model
{
    public const ACTIVE = 'active';

    public const PAUSED = 'paused';

    public const NAME_MAX = 80;

    public const NOTE_MAX = 1000;

    /** Cùng chủ đề + cùng loại bài không lặp trong số ngày này (trước / sau giờ đăng). */
    public const REPEAT_DAYS = 14;

    protected $guarded = ['id'];

    /** Ghi chú: bỏ khoảng trắng thừa đầu / cuối, rỗng -> null. */
    public static function cleanNote(?string $note): ?string
    {
        $note = trim((string) $note);

        return $note === '' ? null : $note;
    }

    public static function cleanName(?string $name): string
    {
        return trim(preg_replace(['/[\x{1F000}-\x{1FFFF}\x{2600}-\x{27BF}\x{FE0F}\x{200D}]/u', '/\s+/u'], ['', ' '], (string) $name));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function posts(): HasMany
    {
        return $this->hasMany(SocialPost::class, 'topic_id');
    }
}
