<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Mẫu bìa của shop, dùng chung mọi kênh (a90-fe note/mau-bia.txt, 2026-12-10): bố cục (code ở content-worker) + chữ / màu
 * chủ shop tự điền + dạng bài được dùng. Bài đăng / bài kế hoạch lưu BẢN CHỤP mẫu (cột cover), sửa / xoá mẫu bài không đổi.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cover_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->string('layout', 20);
            $table->string('label', 30)->nullable();
            $table->string('subtitle', 60)->nullable();
            $table->string('accent', 7);
            $table->json('sample_keys')->nullable();
            $table->timestamps();
        });
        Schema::table('social_posts', function (Blueprint $table) {
            $table->json('cover')->nullable()->after('hook');
        });
        Schema::table('content_plan_items', function (Blueprint $table) {
            $table->json('cover')->nullable()->after('hook');
        });
    }

    public function down(): void
    {
        Schema::table('content_plan_items', fn (Blueprint $table) => $table->dropColumn('cover'));
        Schema::table('social_posts', fn (Blueprint $table) => $table->dropColumn('cover'));
        Schema::dropIfExists('cover_templates');
    }
};
