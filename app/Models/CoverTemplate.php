<?php

namespace App\Models;

use App\Support\PostSamples;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/**
 * Mẫu bìa của shop, dùng chung mọi kênh (a90-fe note/mau-bia.txt, người dùng chốt 2026-12-10).
 *
 * layout = BỐ CỤC, code vẽ ở content-worker (FlowKit content-worker/dang/bia.py); chủ shop chọn bố cục rồi điền các
 * ô bố cục đó có (label, subtitle) + màu nhấn. sample_keys = dạng bài được dùng mẫu; rỗng = chưa dùng được ở đâu.
 * Bài đăng / bài kế hoạch lưu bản chụp (snapshot()), sửa / xoá mẫu bài đã tạo không đổi.
 */
class CoverTemplate extends Model
{
    /** Bài thủ công "Ảnh thường": không phải bài viết mẫu (social_posts.sample_key = null) nhưng vẫn gắn mẫu bìa được. */
    public const SAMPLE_PLAIN = 'anh_thuong';

    /**
     * Bố cục: name, fields (ô chữ chủ shop điền), background (cần 1 ảnh nền riêng), accent (màu nhấn dùng để làm gì),
     * default_accent, opacity (màu nhấn là KHUNG chữ: chỉnh được độ đậm accent_opacity), key_color (có ô màu nhấn riêng
     * cho cụm *...*; tạp chí thì accent đã là màu nhấn). Mọi bố cục có text_color = màu chữ thường (null = tự động).
     */
    public const LAYOUTS = [
        'ghep_4' => [
            'name' => 'Ghép 4 ảnh',
            'description' => 'Ghép 4 ảnh đầu của bài (2x2), hook ở giữa trong khung kiểu TikTok.',
            'fields' => [],
            'background' => false,
            'accent' => 'Màu khung chữ (chữ tự đen / trắng theo độ sáng khung)',
            'default_accent' => '#FFFFFF',
            'opacity' => true,
            'key_color' => true,
        ],
        'tap_chi' => [
            'name' => 'Tạp chí',
            'description' => 'Ảnh nền + lớp tối phía trên, nhãn nhỏ, hook chữ có chân to căn trái, dòng phụ.',
            'fields' => ['label', 'subtitle'],
            'background' => true,
            'accent' => 'Màu nhãn + cụm *...* trong hook',
            'default_accent' => '#FF5CA8',
            'opacity' => false,
            'key_color' => false,
        ],
        'hook_anh_dau' => [
            'name' => 'Hook trên ảnh nền',
            'description' => 'Hook ở giữa 1 ảnh nền, trong khung kiểu TikTok.',
            'fields' => [],
            'background' => true,
            'accent' => 'Màu khung chữ (chữ tự đen / trắng theo độ sáng khung)',
            'default_accent' => '#FFFFFF',
            'opacity' => true,
            'key_color' => true,
        ],
    ];

    /**
     * Dạng bài lập kế hoạch BẮT BUỘC có mẫu bìa (người dùng chốt 2026-12-11): shop chưa có mẫu gắn dạng bài thì không lập
     * kế hoạch, bài gửi lên thiếu cover_template_id bị từ chối.
     */
    public const PLAN_REQUIRED_SAMPLES = ['top_n', 'one_shoe_many_looks', 'shoe_by_style', 'one_shoe_many_styles'];

    public const NAME_MAX = 60;

    public const LABEL_MAX = 30;

    public const SUBTITLE_MAX = 60;

    /** Cỡ chữ hook (% so với cỡ gốc của bố cục), mọi bố cục. */
    public const TEXT_SCALE_MIN = 60;

    public const TEXT_SCALE_MAX = 160;

    /** Độ đậm khung chữ (%) thấp nhất: thấp hơn thì chữ khó đọc. */
    public const OPACITY_MIN = 10;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['sample_keys' => 'array'];
    }

    /** Mẫu dùng được cho dạng bài $sampleKey (null = Ảnh thường). */
    public function scopeForSample(Builder $query, ?string $sampleKey): Builder
    {
        return $query->whereJsonContains('sample_keys', $sampleKey ?? self::SAMPLE_PLAIN);
    }

    public function usableFor(?string $sampleKey): bool
    {
        return in_array($sampleKey ?? self::SAMPLE_PLAIN, $this->sample_keys ?? [], true);
    }

    /**
     * Dạng bài (trong $sampleKeys) bắt buộc có mẫu bìa mà shop chưa có mẫu nào gắn -> [key => tên dạng bài].
     *
     * @param  string[]  $sampleKeys
     * @return array<string, string>
     */
    public static function missingForPlan(int $userId, array $sampleKeys): array
    {
        $options = self::sampleOptions();
        $need = array_values(array_intersect(self::PLAN_REQUIRED_SAMPLES, $sampleKeys, array_keys($options)));
        if (! $need) {
            return [];
        }
        $covered = self::query()->where('user_id', $userId)->pluck('sample_keys')->flatten()->unique()->all();

        return array_intersect_key($options, array_flip(array_diff($need, $covered)));
    }

    public function needsBackground(): bool
    {
        return self::LAYOUTS[$this->layout]['background'] ?? false;
    }

    /**
     * Dạng bài gắn được mẫu bìa: Ảnh thường + bài viết mẫu ĐÃ BẬT có bìa do content-worker dựng (Top N, Outfit - theo
     * sản phẩm, Chọn giày theo Gu). Lookbook (worker phối đồ in hook lên bìa), Unbox / video (không hook) thì không.
     *
     * @return array<string, string> key => tên
     */
    public static function sampleOptions(): array
    {
        $samples = collect(PostSamples::enabled())
            ->filter(fn ($s) => in_array($s['key'], self::PLAN_REQUIRED_SAMPLES, true))
            ->map(fn ($s) => $s['name']);

        return [self::SAMPLE_PLAIN => 'Ảnh thường', ...$samples->all()];
    }

    /** Luật kiểm tra body tạo / sửa mẫu. */
    public static function rules(bool $partial = false): array
    {
        $req = $partial ? ['sometimes', 'required'] : ['required'];

        return [
            'name' => [...$req, 'string', 'max:'.self::NAME_MAX],
            'layout' => [...$req, 'string', Rule::in(array_keys(self::LAYOUTS))],
            'label' => ['sometimes', 'nullable', 'string', 'max:'.self::LABEL_MAX],
            'subtitle' => ['sometimes', 'nullable', 'string', 'max:'.self::SUBTITLE_MAX],
            'accent' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'accent_opacity' => ['sometimes', 'nullable', 'integer', 'between:'.self::OPACITY_MIN.',100'],
            // Màu chữ thường / màu nhấn cụm *...*, null = tự động
            'text_color' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'key_color' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'text_scale' => ['sometimes', 'nullable', 'integer', 'between:'.self::TEXT_SCALE_MIN.','.self::TEXT_SCALE_MAX],
            // Ảnh nền CHỈ để xem trước (upload_path từ POST /social/cover-backgrounds), null = bỏ
            'background_path' => ['sometimes', 'nullable', 'string', 'max:255'],
            'sample_keys' => ['sometimes', 'nullable', 'array'],
            'sample_keys.*' => ['string', Rule::in(array_keys(self::sampleOptions()))],
        ];
    }

    /** Dữ liệu chủ shop gửi -> cột (ô bố cục không có thì null, màu trống = màu mặc định của bố cục). */
    public static function clean(array $data, ?self $current = null): array
    {
        $layout = $data['layout'] ?? $current?->layout;
        $fields = self::LAYOUTS[$layout]['fields'] ?? [];
        $text = fn (string $key) => in_array($key, $fields, true)
            ? (trim((string) (array_key_exists($key, $data) ? $data[$key] : $current?->{$key})) ?: null) : null;
        $accent = array_key_exists('accent', $data) ? $data['accent'] : $current?->accent;
        // Ảnh xem trước: mọi bố cục (Ghép 4: shop tải 1 ảnh đã ghép sẵn, worker vẫn ghép 4 ảnh đầu của bài)
        $background = array_key_exists('background_path', $data) ? $data['background_path'] : $current?->background_path;
        $color = fn (string $key) => ($c = array_key_exists($key, $data) ? $data[$key] : $current?->{$key}) ? strtoupper($c) : null;

        return [
            ...(isset($data['name']) ? ['name' => trim($data['name'])] : []),
            'layout' => $layout,
            'label' => $text('label'),
            'subtitle' => $text('subtitle'),
            'accent' => strtoupper($accent ?: self::LAYOUTS[$layout]['default_accent']),
            'background_path' => $background ?: null,
            // Bố cục không có khung chữ: luôn 100
            'accent_opacity' => (self::LAYOUTS[$layout]['opacity'] ?? false)
                ? (int) ((array_key_exists('accent_opacity', $data) ? $data['accent_opacity'] : $current?->accent_opacity) ?? 100) : 100,
            'text_color' => $color('text_color'),
            // Tạp chí: màu nhấn là accent
            'key_color' => (self::LAYOUTS[$layout]['key_color'] ?? false) ? $color('key_color') : null,
            'text_scale' => (int) ((array_key_exists('text_scale', $data) ? $data['text_scale'] : $current?->text_scale) ?? 100),
            ...(array_key_exists('sample_keys', $data)
                ? ['sample_keys' => array_values(array_unique(array_intersect($data['sample_keys'] ?? [], array_keys(self::sampleOptions()))))]
                : []),
        ];
    }

    /** Bản chụp lưu vào bài (social_posts.cover / content_plan_items.cover). */
    public function snapshot(?array $background = null): array
    {
        return [
            'template_id' => $this->id,
            'name' => $this->name,
            'layout' => $this->layout,
            'label' => $this->label,
            'subtitle' => $this->subtitle,
            'accent' => $this->accent,
            'accent_opacity' => $this->accent_opacity ?? 100,
            'text_color' => $this->text_color,
            'key_color' => $this->key_color,
            'text_scale' => $this->text_scale ?? 100,
            'background' => $background,
        ];
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'layout' => $this->layout,
            'layout_name' => self::LAYOUTS[$this->layout]['name'] ?? $this->layout,
            'needs_background' => $this->needsBackground(),
            'label' => $this->label,
            'subtitle' => $this->subtitle,
            'accent' => $this->accent,
            'accent_opacity' => $this->accent_opacity ?? 100,
            'text_color' => $this->text_color,
            'key_color' => $this->key_color,
            'text_scale' => $this->text_scale ?? 100,
            // Chỉ để xem trước, bài không dùng (snapshot() không chép)
            'background_path' => $this->background_path,
            'background_url' => $this->background_path ? app(\App\Services\MediaStorage::class)->url($this->background_path) : null,
            'sample_keys' => $this->sample_keys ?? [],
            'updated_at' => $this->updated_at,
        ];
    }
}
