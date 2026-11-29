<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bỏ nhóm chủ đề (người dùng yêu cầu 2026-11-29): tab Chủ đề hiện danh sách phẳng, không còn bảng channel_topic_categories
 * và cột channel_topics.category_id (thêm ở migration 2026_11_24_130000).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('channel_topics', function (Blueprint $table) {
            $table->dropConstrainedForeignId('category_id');
        });
        Schema::dropIfExists('channel_topic_categories');
    }

    public function down(): void
    {
        Schema::create('channel_topic_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('channel_id')->constrained()->cascadeOnDelete();
            $table->string('name', 40);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
            $table->unique(['channel_id', 'name']);
        });
        Schema::table('channel_topics', function (Blueprint $table) {
            $table->foreignId('category_id')->nullable()->after('name')->constrained('channel_topic_categories')->nullOnDelete();
        });
    }
};
