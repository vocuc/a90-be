<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Kỳ đánh giá hiệu quả bài đăng của kênh (a90-fe note/so-lieu-tiktok-studio.txt mục 6). data: bản chụp lúc đánh giá. */
class ChannelReview extends Model
{
    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const DISMISSED = 'dismissed';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['data' => 'array', 'decided_at' => 'datetime'];
    }
}
