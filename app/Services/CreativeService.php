<?php

namespace App\Services;

use App\Enums\CreativeStatus;
use App\Exceptions\BusinessException;
use App\Models\AiCreative;
use App\Models\AiCreativeAsset;
use App\Models\CreatorProfile;
use App\Models\Hashtag;
use App\Models\PromptTemplate;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CreativeService
{
    private const CONFIG_FIELDS = ['input_schema', 'prompt_template', 'max_outputs', 'default_aspect_ratio', 'prompt_template_id', 'own_prompt_template', 'own_blocks'];

    public function __construct(
        private SettingService $settings,
        private AuditLogger $audit,
        private MediaStorage $media,
    ) {}

    public function create(User $creator, array $data): AiCreative
    {
        $data = $this->prepareTemplate($data);
        $data['title'] = $this->titleOrDefault($data['title'] ?? null);

        return DB::transaction(function () use ($creator, $data) {
            $creative = AiCreative::query()->create([
                ...Arr::except($data, [...self::CONFIG_FIELDS, 'hashtags']),
                'creator_id' => $creator->id,
                'slug' => $this->makeSlug($data['title']),
                'status' => CreativeStatus::Draft,
                'is_public' => $data['is_public'] ?? false,
            ]);

            $creative->config()->create([
                'max_outputs' => $this->settings->int('generation.default_max_outputs'),
                'default_aspect_ratio' => '1:1',
                ...Arr::only($data, self::CONFIG_FIELDS),
            ]);

            $this->syncHashtags($creative, $data['hashtags'] ?? []);
            $this->attachAssets($creative, $data['input_schema'] ?? []);
            $this->audit->log('creative.create', $creative);

            return $creative;
        });
    }

    public function update(AiCreative $creative, array $data): AiCreative
    {
        $data = $this->prepareTemplate($data, $creative);
        if (array_key_exists('title', $data)) {
            $data['title'] = $this->titleOrDefault($data['title']);
        }

        DB::transaction(function () use ($creative, $data) {
            $creative->update(Arr::except($data, [...self::CONFIG_FIELDS, 'hashtags']));
            if ($creative->wasChanged('is_public')) {
                $this->refreshCreatorCount($creative->creator_id);
            }

            $config = Arr::only($data, self::CONFIG_FIELDS);
            if ($config) {
                $creative->config()->updateOrCreate([], $config);
            }
            if (array_key_exists('input_schema', $data)) {
                $this->attachAssets($creative, $data['input_schema']);
            }
            if (array_key_exists('hashtags', $data)) {
                $this->syncHashtags($creative, $data['hashtags']);
            }

            $this->audit->log('creative.update', $creative, ['fields' => array_keys($data)]);
        });

        return $creative->refresh();
    }

    /** @return string[] lý do chưa đăng được, rỗng nghĩa là đủ điều kiện */
    public function publishBlockers(AiCreative $creative): array
    {
        $creative->loadMissing(['config', 'model']);
        $reasons = [];

        if (! $creative->model?->is_active) {
            $reasons[] = 'Model AI không còn hoạt động.';
        }
        if (trim((string) $creative->config?->prompt_template) === '') {
            $reasons[] = 'Chưa viết Prompt Template.';
        }
        if (! collect($creative->config?->input_schema ?? [])->contains('type', 'image')) {
            $reasons[] = 'Template cần ít nhất 1 trường ảnh.';
        }
        // Không bắt buộc ảnh đại diện: chưa có ảnh thì frontend hiện ảnh mặc định

        return $reasons;
    }

    public function publish(AiCreative $creative): AiCreative
    {
        if (! in_array($creative->status, [CreativeStatus::Draft, CreativeStatus::Paused], true)) {
            throw BusinessException::invalidState('Chỉ đăng được AI Creative ở trạng thái nháp hoặc tạm dừng.');
        }

        if ($reasons = $this->publishBlockers($creative)) {
            throw BusinessException::notPublishable($reasons);
        }

        $creative->update([
            'status' => CreativeStatus::Published,
            'published_at' => $creative->published_at ?? now(),
        ]);
        $this->refreshCreatorCount($creative->creator_id);
        $this->audit->log('creative.publish', $creative);

        return $creative;
    }

    public function pause(AiCreative $creative): AiCreative
    {
        if ($creative->status !== CreativeStatus::Published) {
            throw BusinessException::invalidState('Chỉ tạm dừng được AI Creative đang xuất bản.');
        }

        $creative->update(['status' => CreativeStatus::Paused]);
        $this->refreshCreatorCount($creative->creator_id);
        $this->audit->log('creative.pause', $creative);

        return $creative;
    }

    /** Chỉ xóa cứng được bản nháp chưa từng tạo ảnh. */
    public function delete(AiCreative $creative): void
    {
        if ($creative->status !== CreativeStatus::Draft || $creative->generations()->exists()) {
            throw BusinessException::invalidState('Chỉ xóa được bản nháp chưa tạo ảnh. Creative đang bán thì hãy tạm dừng (pause).');
        }

        $paths = $creative->images()->get(['path', 'thumb_path'])
            ->flatMap(fn ($image) => [$image->path, $image->thumb_path])
            ->merge($creative->assets()->pluck('path'));
        DB::transaction(function () use ($creative) {
            $this->audit->log('creative.delete', $creative, ['title' => $creative->title]);
            $creative->delete();
        });
        $paths->each(fn ($path) => $this->media->delete($path));
    }

    /** Admin ẩn Creative khỏi Marketplace (không đổi trạng thái của Creator). */
    public function hide(AiCreative $creative, ?string $reason = null): AiCreative
    {
        if ($creative->hidden_at === null) {
            $creative->update(['hidden_at' => now()]);
            $this->audit->log('admin.creative.hide', $creative, ['reason' => $reason]);
        }

        return $creative;
    }

    public function unhide(AiCreative $creative): AiCreative
    {
        if ($creative->hidden_at !== null) {
            $creative->update(['hidden_at' => null]);
            $this->audit->log('admin.creative.unhide', $creative);
        }

        return $creative;
    }

    /**
     * Thay toàn bộ hashtag của Creative, giữ thứ tự nhập (xem Hashtag::syncPivot).
     *
     * @param  string[]  $names
     */
    private function syncHashtags(AiCreative $creative, array $names): void
    {
        $creative->hashtags()->sync(Hashtag::syncPivot($names));
        $creative->unsetRelation('hashtags');
    }

    /**
     * Gắn ảnh nguyên liệu ẩn mới tải lên vào Creative (CreativeRequest đã kiểm tra quyền sở hữu).
     * Ảnh không còn dùng vẫn giữ lại vì lượt tạo ảnh cũ có thể đang tham chiếu khi tạo lại.
     */
    private function attachAssets(AiCreative $creative, array $fields): void
    {
        $ids = array_values(CreativeTemplate::hiddenAssetIds($fields));
        if ($ids) {
            AiCreativeAsset::query()->whereIn('id', $ids)->whereNull('creative_id')->update(['creative_id' => $creative->id]);
        }
    }

    /**
     * Chuẩn hóa input_schema; tỉ lệ mặc định lấy từ trường tỉ lệ khung hình.
     * Prompt: lưu prompt riêng (own_prompt_template), block riêng (own_blocks) và bản gộp với Template (prompt_template)
     * để tạo ảnh. Gửi blocks thì prompt riêng = các block ghép lại (option dài nhất); gửi prompt chữ không kèm blocks
     * thì bỏ block cũ.
     */
    private function prepareTemplate(array $data, ?AiCreative $creative = null): array
    {
        $blocks = array_key_exists('blocks', $data) && is_array($data['blocks']) ? PromptTemplate::normalizeOwnBlocks($data['blocks']) : null;
        $hasBlocks = array_key_exists('blocks', $data);
        unset($data['blocks']);
        if ($blocks !== null) {
            $data['own_blocks'] = $blocks;
            $data['prompt_template'] = PromptTemplate::compose($blocks);
        } elseif ($hasBlocks || array_key_exists('prompt_template', $data)) {
            $data['own_blocks'] = null;
        }

        if (array_key_exists('prompt_template', $data) || array_key_exists('prompt_template_id', $data)) {
            $config = $creative?->config;
            $templateId = array_key_exists('prompt_template_id', $data) ? $data['prompt_template_id'] : $config?->prompt_template_id;
            $own = array_key_exists('prompt_template', $data) ? (string) $data['prompt_template'] : (string) $config?->ownPrompt();
            $data['prompt_template_id'] = $templateId;
            $data['own_prompt_template'] = $own;
            $data['prompt_template'] = PromptTemplate::mergeFor($templateId ? (int) $templateId : null, $own);
        }

        if (empty($data['input_schema'])) {
            return $data;
        }

        $data['input_schema'] = CreativeTemplate::normalize($data['input_schema']);
        $data['default_aspect_ratio'] = CreativeTemplate::aspectField($data['input_schema'])['default_value'];

        return $data;
    }

    private function refreshCreatorCount(int $creatorId): void
    {
        CreatorProfile::query()->where('user_id', $creatorId)->update([
            'creative_count' => AiCreative::query()
                ->where('creator_id', $creatorId)
                ->where('status', CreativeStatus::Published)
                ->where('is_public', true)
                ->count(),
        ]);
    }

    /** Tiêu đề không bắt buộc: bỏ trống thì đặt theo thời gian tạo, vd MS20261026153045. */
    private function titleOrDefault(?string $title): string
    {
        $title = trim((string) $title);

        return $title !== '' ? $title : 'MS'.now()->format('YmdHis');
    }

    private function makeSlug(string $title): string
    {
        $base = Str::limit(Str::slug($title), 170, '') ?: 'creative';

        do {
            $slug = $base.'-'.Str::lower(Str::random(6));
        } while (AiCreative::query()->where('slug', $slug)->exists());

        return $slug;
    }
}
