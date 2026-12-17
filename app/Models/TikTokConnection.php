<?php

namespace App\Models;

use App\Enums\TikTokConnectionStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Tài khoản TikTok của 1 kênh, ủy quyền cho A51 CHỈ ĐỌC số liệu (a90-fe note/test-san-pham-moi.txt). Token không trả ra API. */
class TikTokConnection extends Model
{
    public const REQUIRED_SCOPE = 'video.list';

    protected $table = 'tiktok_connections';

    protected $guarded = ['id'];

    protected $hidden = ['access_token', 'refresh_token'];

    protected function casts(): array
    {
        return [
            'status' => TikTokConnectionStatus::class,
            'access_token' => 'encrypted',
            'refresh_token' => 'encrypted',
            'access_token_expires_at' => 'datetime',
            'refresh_token_expires_at' => 'datetime',
            'connected_at' => 'datetime',
            'last_synced_at' => 'datetime',
            'studio_read_at' => 'datetime',
            'last_error' => 'array',
        ];
    }

    public function channel(): BelongsTo
    {
        return $this->belongsTo(Channel::class);
    }

    public function isUsable(): bool
    {
        return $this->status === TikTokConnectionStatus::Active;
    }

    public static function hasRequiredScope(?string $scope): bool
    {
        return in_array(self::REQUIRED_SCOPE, array_map('trim', explode(',', (string) $scope)), true);
    }
}
