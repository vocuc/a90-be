<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kho nguyên liệu (a90-fe note/kho-nguyen-lieu.txt, chốt 2026-12-08): lô tự động tạo sẵn cho từng sản phẩm x kênh khi
 * worker tạo ảnh rảnh. stock_state: null = lô thường; waiting (đang vẽ) | ready (xong hết, chưa dùng) | used (đã gắn bài
 * unboxing) | failed (có ảnh lỗi, ra khỏi kho vĩnh viễn).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('image_batches', function (Blueprint $table) {
            $table->string('stock_state', 10)->nullable();
            $table->timestamp('stock_used_at')->nullable();
            $table->index(['channel_id', 'stock_state']);
        });
    }

    public function down(): void
    {
        Schema::table('image_batches', function (Blueprint $table) {
            $table->dropIndex(['channel_id', 'stock_state']);
            $table->dropColumn(['stock_state', 'stock_used_at']);
        });
    }
};
