<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Id outfit OOTD (otd.a51.vn) worker phối đồ đã vẽ ra ảnh outfit này (2026-12-02). Worker gửi kèm khi nộp ảnh; bài
 * "Outfit - theo sản phẩm" in mã "MS<outfit_id>" lên slide thay cho "MS1, MS2...". null = ảnh cũ / không phải ảnh outfit.
 * outfit_title = tên outfit OOTD (bài "Chọn giày theo Gu" in lên slide
 * sản phẩm). Không có khoá ngoại: outfit nằm ở hệ thống OOTD khác.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('generations', function (Blueprint $table) {
            $table->unsignedBigInteger('outfit_id')->nullable()->after('channel_id');
            // Tên outfit OOTD (bài "Chọn giày theo Gu" in lên slide sản phẩm)
            $table->string('outfit_title')->nullable()->after('outfit_id');
        });
    }

    public function down(): void
    {
        Schema::table('generations', function (Blueprint $table) {
            $table->dropColumn(['outfit_id', 'outfit_title']);
        });
    }
};
