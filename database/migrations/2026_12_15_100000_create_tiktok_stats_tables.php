<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Kết nối TikTok theo kênh + số liệu bài đăng theo ngày (a90-fe note/test-san-pham-moi.txt mục 8, giai đoạn 1). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tiktok_connections', function (Blueprint $table) {
            $table->id();
            // 1 kênh A51 = đúng 1 tài khoản TikTok
            $table->foreignId('channel_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('open_id', 100)->unique();
            $table->string('display_name', 100)->nullable();
            $table->string('username', 100)->nullable(); // lấy từ link bài đăng
            $table->string('avatar_url', 1000)->nullable();
            $table->string('scope', 255)->nullable();
            $table->text('access_token'); // mã hoá
            $table->timestamp('access_token_expires_at')->nullable();
            $table->text('refresh_token'); // mã hoá
            $table->timestamp('refresh_token_expires_at')->nullable();
            $table->string('status', 20)->default('active'); // active | expired
            $table->json('last_error')->nullable();
            $table->timestamp('connected_at')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'last_synced_at']);
        });

        // Mọi bài công khai trên TikTok của kênh, cả bài không đăng từ A51 (tính mức view thường của kênh)
        Schema::create('tiktok_videos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('channel_id')->constrained()->cascadeOnDelete();
            $table->string('open_id', 100);
            $table->string('video_id', 50)->unique();
            $table->foreignId('social_post_id')->nullable()->unique()->constrained('social_posts')->nullOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->text('caption')->nullable();
            $table->unsignedInteger('duration')->default(0); // giây; 0 = bài ảnh
            $table->string('share_url', 500)->nullable();
            $table->timestamps();
            $table->index(['channel_id', 'posted_at']);
        });

        // 1 dòng / bài / ngày; đọc lại trong ngày thì ghi đè
        Schema::create('tiktok_video_stats', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tiktok_video_id')->constrained('tiktok_videos')->cascadeOnDelete();
            $table->date('read_on');
            $table->unsignedBigInteger('view_count')->default(0);
            $table->unsignedInteger('like_count')->default(0);
            $table->unsignedInteger('comment_count')->default(0);
            $table->unsignedInteger('share_count')->default(0);
            $table->timestamps();
            $table->unique(['tiktok_video_id', 'read_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tiktok_video_stats');
        Schema::dropIfExists('tiktok_videos');
        Schema::dropIfExists('tiktok_connections');
    }
};
