<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** 1 bài (ảnh hoặc video) trên tài khoản TikTok của kênh. social_post_id null: caption không có [ID bài A51]. */
class TikTokVideo extends Model
{
    protected $table = 'tiktok_videos';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['posted_at' => 'datetime', 'duration' => 'integer'];
    }

    public function post(): BelongsTo
    {
        return $this->belongsTo(SocialPost::class, 'social_post_id');
    }

    public function stats(): HasMany
    {
        return $this->hasMany(TikTokVideoStat::class, 'tiktok_video_id')->orderBy('read_on');
    }

    public function latestStat(): HasOne
    {
        return $this->hasOne(TikTokVideoStat::class, 'tiktok_video_id')->ofMany('read_on', 'max');
    }

    public function insights(): HasMany
    {
        return $this->hasMany(TikTokVideoInsight::class, 'tiktok_video_id');
    }

    /** Số liệu sâu từ TikTok Studio, lần đọc gần nhất; null: chưa đọc được. */
    public function insight(): HasOne
    {
        return $this->hasOne(TikTokVideoInsight::class, 'tiktok_video_id')->ofMany('id', 'max');
    }
}
