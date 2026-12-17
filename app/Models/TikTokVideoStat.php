<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Số liệu 1 bài TikTok đọc trong 1 ngày. */
class TikTokVideoStat extends Model
{
    protected $table = 'tiktok_video_stats';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'read_on' => 'date', 'view_count' => 'integer', 'like_count' => 'integer',
            'comment_count' => 'integer', 'share_count' => 'integer', 'save_count' => 'integer',
        ];
    }
}
