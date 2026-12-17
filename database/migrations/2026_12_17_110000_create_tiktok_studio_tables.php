<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Số liệu đọc từ TikTok Studio, thứ API TikTok không có (a90-fe note/so-lieu-tiktok-studio.txt). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tiktok_video_stats', function (Blueprint $table) {
            $table->unsignedInteger('save_count')->nullable()->after('share_count'); // null: hôm đó chỉ đọc qua API
        });

        // Mỗi bài đọc 2 lần: d4 (đủ 4 ngày tuổi), d14 (đủ 14 ngày tuổi); số cộng dồn từ lúc đăng
        Schema::create('tiktok_video_insights', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tiktok_video_id')->constrained('tiktok_videos')->cascadeOnDelete();
            $table->string('stage', 5);
            $table->timestamp('read_at')->nullable();
            $table->unsignedInteger('photo_count')->nullable(); // null = video
            $table->unsignedBigInteger('play_seconds')->nullable();
            $table->decimal('avg_watch', 8, 2)->nullable(); // giây
            $table->decimal('finish_rate', 6, 4)->nullable(); // 0-1, các tỉ lệ dưới cũng vậy
            $table->decimal('photos_viewed', 6, 2)->nullable(); // số ảnh xem trung bình
            $table->json('photo_retention')->nullable(); // [1, 0.21, 0.12]: tỉ lệ người xem tới ảnh thứ k
            $table->unsignedInteger('new_followers')->nullable();
            $table->unsignedInteger('viewers')->nullable();
            $table->decimal('new_viewer_rate', 6, 4)->nullable();
            $table->decimal('follower_rate', 6, 4)->nullable();
            $table->json('sources')->nullable(); // { "Search": 0.65, "For You": 0.1, ... }
            $table->json('search_terms')->nullable(); // [{ term, share }]: share = phần trong lượt view từ Tìm kiếm
            $table->timestamps();
            $table->unique(['tiktok_video_id', 'stage']);
        });

        // Số cả kênh theo ngày
        Schema::create('tiktok_channel_stats', function (Blueprint $table) {
            $table->id();
            $table->foreignId('channel_id')->constrained()->cascadeOnDelete();
            $table->date('stat_on');
            foreach (['views', 'profile_views', 'likes', 'comments', 'shares', 'followers', 'reached'] as $column) {
                $table->unsignedBigInteger($column)->nullable();
            }
            $table->timestamps();
            $table->unique(['channel_id', 'stat_on']);
        });

        Schema::table('tiktok_connections', function (Blueprint $table) {
            $table->timestamp('studio_read_at')->nullable()->after('last_synced_at');
        });

        // Dạng hook (App\Support\HookTypes), Claude phân loại lúc đánh giá; null: chưa phân loại
        Schema::table('social_posts', function (Blueprint $table) {
            $table->string('hook_type', 20)->nullable()->after('hook');
        });

        // Kỳ đánh giá dạng bài + dạng hook, 3 ngày / lần
        Schema::create('channel_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('channel_id')->constrained()->cascadeOnDelete();
            $table->string('status', 20)->default('pending'); // pending | approved | dismissed
            $table->json('data');
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->index(['channel_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('channel_reviews');
        Schema::table('social_posts', fn (Blueprint $table) => $table->dropColumn('hook_type'));
        Schema::table('tiktok_connections', fn (Blueprint $table) => $table->dropColumn('studio_read_at'));
        Schema::dropIfExists('tiktok_channel_stats');
        Schema::dropIfExists('tiktok_video_insights');
        Schema::table('tiktok_video_stats', fn (Blueprint $table) => $table->dropColumn('save_count'));
    }
};
