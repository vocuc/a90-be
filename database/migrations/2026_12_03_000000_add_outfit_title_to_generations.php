<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bù cột outfit_title (2026-12-03): cột này được thêm SAU vào migration 2026_12_02_110000 khi prod đã chạy bản cũ
 * (chỉ có outfit_id) -> prod thiếu cột, worker phối đồ nộp ảnh bị 500. Máy đã chạy bản mới thì có cột rồi: bỏ qua.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('generations', 'outfit_title')) {
            return;
        }
        Schema::table('generations', function (Blueprint $table) {
            // Tên outfit OOTD (bài "Chọn giày theo Gu" in lên slide sản phẩm)
            $table->string('outfit_title')->nullable()->after('outfit_id');
        });
    }

    public function down(): void
    {
        // Không xoá: cột thuộc migration 2026_12_02_110000 (bản mới) trên các máy đã chạy bản đó.
    }
};
