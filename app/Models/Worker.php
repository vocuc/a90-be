<?php

namespace App\Models;

use App\Enums\OutputStatus;
use App\Enums\SocialPostStatus;
use App\Exceptions\BusinessException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Máy nội bộ, có loại (note/quan-ly-worker.txt ở repo frontend), gắn nhiều tài khoản A51 (users, admin gắn ở trang
 * Worker); một tài khoản có nhiều worker cùng loại:
 * - image: nhận job tạo ảnh của các tài khoản được gắn (GET /api/v1/jobs).
 * - publish: chủ shop (tài khoản được gắn) chọn ở trang bài đăng, nhận bài được giao (GET /api/v1/post-jobs,
 *   note/gop-luong-dang-bai.txt); lấy ảnh tạo video / đồng bộ template (GET /api/v1/video-images,
 *   PUT /api/v1/video-templates/sync).
 * Đổi loại / bỏ tài khoản bị chặn khi worker còn việc dở (WorkerAssignment).
 */
class Worker extends Model
{
    public const TYPE_IMAGE = 'image';

    public const TYPE_PUBLISH = 'publish';

    /** Worker phối đồ (skill Claude): nhận ảnh bìa / ảnh outfit của lô phối đồ qua /v1/jobs. */
    public const TYPE_OUTFIT = 'outfit';

    /** Content-worker: dựng ảnh hoàn chỉnh bài ảnh kênh từ nguyên liệu A51 (in chữ, ghép bìa...) qua /v1/content-jobs
     * (a90-fe note/xay-kenh-tiktok/worker-content.txt). */
    public const TYPE_CONTENT = 'content';

    /** Worker lập chủ đề: nhận việc "xây dựng chủ đề tự động" của kênh, gọi skill Claude /lap-chu-de rồi trả chủ đề
     * (a90-fe note/xay-kenh-tiktok/worker-lap-chu-de.txt). */
    public const TYPE_TOPIC = 'topic';

    /** Worker gắn tag sản phẩm: nhận việc "Gắn tag bằng AI" (chủ shop chọn sản phẩm), gọi skill Claude /gan-tag-san-pham
     * (a90-fe note/xay-kenh-tiktok/worker-gan-tag.txt). */
    public const TYPE_TAG = 'tag';

    /** Worker ĐIỀU PHỐI: 1 token / máy, nhận nhiều loại việc (DISPATCH_TYPES) rồi giao bộ xử lý con trên máy
     * (a90-fe note/worker-dieu-phoi.txt). Thay cho worker riêng từng loại dựng nội dung / lập chủ đề / gắn tag. */
    public const TYPE_DISPATCH = 'dispatch';

    /** Lập kế hoạch kênh (skill Claude /lap-ke-hoach) khi chủ shop bấm "Lập kế hoạch mới" (a90-fe
     * note/xay-kenh-tiktok/worker-lap-ke-hoach.txt). Chỉ worker điều phối làm, không tạo worker riêng loại này. */
    public const TYPE_PLAN = 'plan';

    /** Đọc ảnh chat + tra địa chỉ đơn GHN (skill Claude /doc-don-ghn). Chỉ worker điều phối làm. */
    public const TYPE_ADDRESS = 'address';

    /** Loại việc worker điều phối làm được (đợt 1, người dùng chốt 2026-11-21; thêm plan cùng ngày). */
    public const DISPATCH_TYPES = [self::TYPE_CONTENT, self::TYPE_TOPIC, self::TYPE_TAG, self::TYPE_PLAN, self::TYPE_ADDRESS];

    public const TYPES = [self::TYPE_IMAGE, self::TYPE_PUBLISH, self::TYPE_OUTFIT, self::TYPE_CONTENT, self::TYPE_TOPIC, self::TYPE_TAG, self::TYPE_DISPATCH];

    /** Loại admin chọn khi tạo / đổi worker: dựng nội dung / lập chủ đề / gắn tag gộp vào Điều phối. */
    public const CREATABLE_TYPES = [self::TYPE_IMAGE, self::TYPE_OUTFIT, self::TYPE_PUBLISH, self::TYPE_DISPATCH];

    protected $guarded = ['id'];

    protected $attributes = [
        'type' => self::TYPE_PUBLISH,
    ];

    /** Worker đang bật được gắn cho tài khoản $userId; $type: chỉ worker loại đó. */
    public function scopeAssignedTo(Builder $query, int $userId, ?string $type = null): Builder
    {
        return $query->where('is_active', true)
            // Worker điều phối làm được các loại DISPATCH_TYPES
            ->when($type, fn (Builder $q) => $q->where(fn (Builder $t) => $t->where('type', $type)
                ->when(in_array($type, self::DISPATCH_TYPES, true), fn (Builder $d) => $d->orWhere('type', self::TYPE_DISPATCH))))
            ->whereHas('users', fn (Builder $u) => $u->whereKey($userId));
    }

    /**
     * Worker tạo ảnh người dùng chọn khi tạo ảnh / tạo lô (note/chon-worker-tao-anh.txt ở repo frontend): phải là worker
     * loại image đang bật được gắn cho tài khoản, sai -> 422 errors["worker_id"]. null (không gửi) -> null.
     */
    public static function imageWorkerIdFor(int $userId, mixed $workerId): ?int
    {
        if ($workerId === null || $workerId === '') {
            return null;
        }

        $valid = self::query()->assignedTo($userId, self::TYPE_IMAGE)->whereKey((int) $workerId)->exists();
        if (! $valid) {
            throw ValidationException::withMessages(['worker_id' => self::query()->assignedTo($userId, self::TYPE_IMAGE)->exists()
                ? 'Worker tạo ảnh không còn được gắn cho tài khoản, chọn worker khác.'
                : 'Tài khoản chưa được gắn worker tạo ảnh, liên hệ A51 để được gắn.']);
        }

        return (int) $workerId;
    }

    /** Worker phối đồ (bắt buộc) cho lô phối đồ: phải là worker loại outfit đang bật được gắn cho tài khoản. */
    public static function outfitWorkerIdFor(int $userId, mixed $workerId): int
    {
        $valid = $workerId !== null && $workerId !== ''
            && self::query()->assignedTo($userId, self::TYPE_OUTFIT)->whereKey((int) $workerId)->exists();
        if (! $valid) {
            throw ValidationException::withMessages(['worker_id' => self::query()->assignedTo($userId, self::TYPE_OUTFIT)->exists()
                ? 'Chọn worker phối đồ được gắn cho tài khoản.'
                : 'Tài khoản chưa được gắn worker phối đồ, liên hệ A51 để được gắn.']);
        }

        return (int) $workerId;
    }

    public static function typeLabel(string $type): string
    {
        return match ($type) {
            self::TYPE_IMAGE => 'Tạo ảnh',
            self::TYPE_OUTFIT => 'Phối đồ',
            self::TYPE_CONTENT => 'Dựng nội dung',
            self::TYPE_TOPIC => 'Lập chủ đề',
            self::TYPE_TAG => 'Gắn tag sản phẩm',
            self::TYPE_PLAN => 'Lập kế hoạch',
            self::TYPE_ADDRESS => 'Đọc đơn GHN',
            self::TYPE_DISPATCH => 'Điều phối',
            default => 'Đăng bài',
        };
    }

    /** Loại việc worker nhận (worker điều phối: nhiều loại). */
    public function jobTypes(): array
    {
        return $this->type === self::TYPE_DISPATCH ? self::DISPATCH_TYPES : [$this->type];
    }

    public function hasType(string $type): bool
    {
        return in_array($type, $this->jobTypes(), true);
    }

    public function isImage(): bool
    {
        return $this->type === self::TYPE_IMAGE;
    }

    public function isPublish(): bool
    {
        return $this->type === self::TYPE_PUBLISH;
    }

    protected $hidden = ['token_hash', 'token_encrypted'];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'last_seen_at' => 'datetime',
            'token_encrypted' => 'encrypted',
        ];
    }

    /**
     * Tạo worker mới, trả về [worker, token]. DB lưu hash (xác thực) + bản mã hoá (admin xem lại ở trang Worker).
     */
    public static function register(string $name, string $type = self::TYPE_IMAGE): array
    {
        $token = Str::random(64);
        $worker = self::query()->create([
            'name' => $name,
            'type' => $type,
            'token_hash' => self::hashToken($token),
            'token_encrypted' => $token,
        ]);

        return [$worker, $token];
    }

    /** Đổi token: token cũ hết hiệu lực ngay (máy đang chạy token cũ bị 401). Trả về token mới. */
    public function regenerateToken(): string
    {
        $token = Str::random(64);
        $this->forceFill(['token_hash' => self::hashToken($token), 'token_encrypted' => $token])->save();

        return $token;
    }

    /** Token để admin xem lại; null với worker tạo trước khi lưu token mã hoá. */
    public function plainToken(): ?string
    {
        return $this->token_encrypted;
    }

    public static function findActiveByToken(?string $token): ?self
    {
        if (! $token) {
            return null;
        }

        return self::query()->where('token_hash', self::hashToken($token))->where('is_active', true)->first();
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Tài khoản A51 được gắn (admin gắn ở trang Worker). image: nhận job tạo ảnh của các tài khoản này; publish: các shop
     * chọn được worker để đăng bài. Chưa gắn tài khoản nào -> không nhận việc.
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'worker_user')->withPivot('created_at');
    }

    /**
     * Số việc worker đang dở (chặn đổi loại / bỏ tài khoản): image: ảnh worker đã nhận chưa trả; publish: bài được giao
     * đang chờ đăng hoặc đang đăng. $userId: chỉ việc của tài khoản đó.
     */
    public function pendingJobCount(?int $userId = null): int
    {
        if ($this->type !== self::TYPE_PUBLISH) {
            // Việc worker đã nhận chưa trả (worker_jobs: ảnh, lô phối đồ, dựng bài)
            return WorkerJob::query()
                ->where('worker_id', $this->id)
                ->where('status', WorkerJob::PROCESSING)
                ->when($userId, fn ($q) => $q->where('user_id', $userId))
                ->count();
        }

        return $this->posts()
            ->whereIn('status', [SocialPostStatus::Queued, SocialPostStatus::Publishing])
            ->when($userId, fn ($q) => $q->where('user_id', $userId))
            ->count();
    }

    /** Worker gọi API không đúng loại của nó (vd worker tạo ảnh gọi /video-images): 409 WORKER_TYPE_MISMATCH. */
    public function assertType(string $type): void
    {
        if (! $this->hasType($type)) {
            throw new BusinessException(
                'WORKER_TYPE_MISMATCH',
                "Worker \"{$this->name}\" là loại ".self::typeLabel($this->type).', không làm việc '.self::typeLabel($type).'.',
                409,
            );
        }
    }

    /** Bài đăng được giao cho worker (loại publish). */
    public function posts(): HasMany
    {
        return $this->hasMany(SocialPost::class);
    }
}
