<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ảnh nền của mẫu bìa CHỈ để chủ shop xem trước ở trang Mẫu bìa (a90-fe note/mau-bia.txt). Bài tạo tay và lập kế hoạch
 * không dùng ảnh này: nền bìa vẫn chọn riêng từng bài.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cover_templates', function (Blueprint $table) {
            $table->string('background_path')->nullable()->after('accent');
        });
    }

    public function down(): void
    {
        Schema::table('cover_templates', function (Blueprint $table) {
            $table->dropColumn('background_path');
        });
    }
};
