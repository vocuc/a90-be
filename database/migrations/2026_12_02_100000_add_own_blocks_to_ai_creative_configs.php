<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Prompt riêng của Creative soạn bằng block như Template (2026-12-02): [{ title, content, options[] }].
 * own_prompt_template vẫn là bản ghép (option dài nhất) để gộp với Template / kiểm tra như cũ.
 * null = Creative cũ hoặc gửi prompt dạng chữ: prompt riêng chỉ là own_prompt_template.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_creative_configs', function (Blueprint $table) {
            $table->json('own_blocks')->nullable()->after('own_prompt_template');
        });
    }

    public function down(): void
    {
        Schema::table('ai_creative_configs', function (Blueprint $table) {
            $table->dropColumn('own_blocks');
        });
    }
};
