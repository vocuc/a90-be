<?php

namespace App\Models;

use App\Enums\SocialPlatform;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    protected $fillable = [
        'name',
        'email',
        'password',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected $attributes = [
        'role' => 'user',
        'status' => 'active',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'workers_paused_at' => 'datetime',
            'password' => 'hashed',
            'role' => UserRole::class,
            'status' => UserStatus::class,
        ];
    }

    /** Chủ tài khoản đang tạm dừng worker (công tắc ở trang Quản lý worker, 2026-12-04). */
    public function workersPaused(): bool
    {
        return $this->workers_paused_at !== null;
    }

    /**
     * Truy vấn con: id tài khoản đang tạm dừng worker. Mọi chỗ worker nhận việc mới lọc whereNotIn(user_id, đây): việc vẫn
     * xếp hàng, bật lại thì chạy tiếp; việc đang làm vẫn trả kết quả được.
     */
    public static function workersPausedIds(): Builder
    {
        return static::query()->select('id')->whereNotNull('workers_paused_at');
    }

    public function isAdmin(): bool
    {
        return $this->role === UserRole::Admin;
    }

    public function isActive(): bool
    {
        return $this->status === UserStatus::Active;
    }

    public function creatorProfile(): HasOne
    {
        return $this->hasOne(CreatorProfile::class);
    }

    public function socialAccounts(): HasMany
    {
        return $this->hasMany(SocialAccount::class);
    }

    public function creatives(): HasMany
    {
        return $this->hasMany(AiCreative::class, 'creator_id');
    }

    /** Các kênh của shop (a90-fe note/xay-kenh-tiktok/dac-ta-giai-doan-1.txt). */
    public function channels(): HasMany
    {
        return $this->hasMany(Channel::class);
    }

    /** Chủ đề nội dung của shop, dùng chung mọi kênh (2026-12-04; a90-fe note/xay-kenh-tiktok/chu-de-va-tag-san-pham.txt mục 4). */
    public function topics(): HasMany
    {
        return $this->hasMany(ChannelTopic::class);
    }

    /** Mẫu bìa của shop, dùng chung mọi kênh (a90-fe note/mau-bia.txt). */
    public function coverTemplates(): HasMany
    {
        return $this->hasMany(CoverTemplate::class);
    }

    /** CŨ - kho hashtag theo shop, chỉ còn để chép sang kênh đầu tiên (nay kho hashtag nằm ở từng kênh). */
    public function shopHashtags(): BelongsToMany
    {
        return $this->belongsToMany(Hashtag::class, 'shop_hashtag', 'owner_id')
            ->withPivot('sort_order')
            ->orderByPivot('sort_order');
    }

    /** Logo chèn vào ảnh: ảnh đại diện shop. */
    public function logoPath(): ?string
    {
        return $this->creatorProfile?->avatar_path;
    }
}
