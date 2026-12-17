<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Số liệu sâu của 1 bài đọc từ TikTok Studio; stage d4 = đủ 4 ngày tuổi, d14 = đủ 14 ngày (a90-fe note/so-lieu-tiktok-studio.txt). Tỉ lệ 0-1. */
class TikTokVideoInsight extends Model
{
    protected $table = 'tiktok_video_insights';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'read_at' => 'datetime', 'avg_watch' => 'float', 'finish_rate' => 'float', 'photos_viewed' => 'float',
            'new_viewer_rate' => 'float', 'follower_rate' => 'float',
            'photo_retention' => 'array', 'sources' => 'array', 'search_terms' => 'array',
        ];
    }
}
