<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bộ đồ OOTD lệnh lập kế hoạch đã chọn cho từng ảnh outfit của lô: [[id chính, id dự phòng...], ...] theo thứ tự ảnh outfit.
 * null = lô cũ / lô tạo tay: worker phối đồ tự chọn theo hashtag như trước.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('image_batches', function (Blueprint $table) {
            $table->json('outfit_picks')->nullable()->after('outfit_labels');
        });
    }

    public function down(): void
    {
        Schema::table('image_batches', function (Blueprint $table) {
            $table->dropColumn('outfit_picks');
        });
    }
};
