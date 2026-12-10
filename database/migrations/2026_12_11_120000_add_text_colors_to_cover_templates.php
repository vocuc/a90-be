<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Màu chữ của mẫu bìa (a90-fe note/mau-bia.txt): text_color = chữ thường, key_color = cụm *...* của bố cục có khung
 * (tạp chí dùng accent làm màu nhấn). null = tự động như trước.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cover_templates', function (Blueprint $table) {
            $table->string('text_color', 7)->nullable()->after('accent_opacity');
            $table->string('key_color', 7)->nullable()->after('text_color');
        });
    }

    public function down(): void
    {
        Schema::table('cover_templates', function (Blueprint $table) {
            $table->dropColumn(['text_color', 'key_color']);
        });
    }
};
