<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Video tài nguyên của sản phẩm (trang Tài nguyên sản phẩm, tab Video; 2026-12-08). source: shop = chủ shop tự tải lên;
 * flow = video tạo bằng Google Flow (làm sau). Mỗi tài khoản thấy video của chính mình (sản phẩm được chia sẻ cũng vậy).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_videos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('channel_id')->nullable()->constrained()->nullOnDelete();
            $table->string('source', 10)->default('shop');
            $table->string('path');
            $table->string('thumb_path')->nullable();
            $table->string('mime', 50);
            $table->unsignedBigInteger('size_bytes');
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->string('original_name')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'product_id', 'channel_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_videos');
    }
};
