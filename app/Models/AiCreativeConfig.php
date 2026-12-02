<?php

namespace App\Models;

use App\Services\CreativeTemplate;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiCreativeConfig extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'input_schema' => 'array',
            'own_blocks' => 'array',
        ];
    }

    public function creative(): BelongsTo
    {
        return $this->belongsTo(AiCreative::class, 'creative_id');
    }

    public function promptTemplate(): BelongsTo
    {
        return $this->belongsTo(PromptTemplate::class, 'prompt_template_id');
    }

    /** Prompt riêng của Creative (không gồm phần Template). Creative cũ chưa có cột này thì prompt_template là của riêng nó. */
    public function ownPrompt(): string
    {
        return (string) ($this->own_prompt_template ?? ($this->prompt_template_id ? '' : $this->prompt_template));
    }

    /** Block riêng của Creative có option ngẫu nhiên không. */
    public function ownHasOptions(): bool
    {
        return collect($this->own_blocks ?? [])->contains(fn ($b) => is_array($b) && PromptTemplate::options($b) !== []);
    }

    /**
     * Prompt dùng cho 1 lần tạo ảnh: block (của Template hoặc của Creative) có option thì gộp lại,
     * mỗi block lấy ngẫu nhiên 1 option. Không có option -> dùng bản gộp đã lưu (prompt_template).
     */
    public function generationPrompt(): string
    {
        $template = $this->prompt_template_id ? $this->promptTemplate : null;
        $ownOptions = $this->ownHasOptions();
        if (! $template?->hasOptions() && ! $ownOptions) {
            return (string) $this->prompt_template;
        }

        $pick = PromptTemplate::randomPick();
        $own = $ownOptions ? PromptTemplate::compose($this->own_blocks, $pick) : $this->ownPrompt();

        return $template
            ? PromptTemplate::merge($template->blocks ?? [], $own, $pick)
            : CreativeTemplate::mergePrompt($own);
    }
}
