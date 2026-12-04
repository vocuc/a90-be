<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Chủ đề dùng CHUNG cho mọi kênh của shop (người dùng chốt 2026-12-04): channel_topics thuộc shop (user_id) thay vì 1 kênh,
 * tên duy nhất trong shop, bật / tắt chung. Chủ đề trùng tên giữa các kênh gộp làm một: giữ chủ đề cũ nhất, ghi chú lấy
 * bản không trống sửa gần nhất, đang bật nếu 1 bản đang bật, nguồn owner nếu 1 bản do shop sửa; bài đăng / bài kế hoạch
 * chuyển sang chủ đề đã gộp. Lượt xây dựng chủ đề tự động (worker_jobs type topic) từ nay theo shop (channel_id null).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('channel_topics', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->after('id')->constrained()->cascadeOnDelete();
        });
        DB::table('channel_topics')->update([
            'user_id' => DB::raw('(SELECT channels.user_id FROM channels WHERE channels.id = channel_topics.channel_id)'),
        ]);

        // Gộp trùng tên trong shop (so tên theo collation của DB, giống ràng buộc unique)
        foreach (DB::table('channel_topics')->orderBy('id')->get() as $topic) {
            if (! DB::table('channel_topics')->where('id', $topic->id)->exists()) {
                continue;
            }
            $same = DB::table('channel_topics')->where('user_id', $topic->user_id)->where('name', $topic->name)
                ->where('id', '>', $topic->id)->get();
            if ($same->isEmpty()) {
                continue;
            }
            // collect() mới: prepend() sửa luôn $same, id chủ đề giữ lại sẽ lọt vào danh sách xoá
            $all = collect([$topic])->concat($same);
            $note = $all->filter(fn ($t) => trim((string) $t->note) !== '')->sortByDesc('updated_at')->first()?->note;
            DB::table('channel_topics')->where('id', $topic->id)->update([
                'note' => $note,
                'status' => $all->contains('status', 'active') ? 'active' : $topic->status,
                'source' => $all->contains('source', 'owner') ? 'owner' : $topic->source,
            ]);
            $ids = $same->pluck('id')->all();
            DB::table('social_posts')->whereIn('topic_id', $ids)->update(['topic_id' => $topic->id]);
            DB::table('content_plan_items')->whereIn('topic_id', $ids)->update(['topic_id' => $topic->id]);
            DB::table('channel_topics')->whereIn('id', $ids)->delete();
        }

        Schema::table('channel_topics', function (Blueprint $table) {
            $table->dropForeign(['channel_id']);
            $table->dropUnique(['channel_id', 'name']);
        });
        Schema::table('channel_topics', function (Blueprint $table) {
            $table->dropColumn('channel_id');
            $table->foreignId('user_id')->nullable(false)->change();
            $table->unique(['user_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::table('channel_topics', function (Blueprint $table) {
            $table->foreignId('channel_id')->nullable()->after('id')->constrained()->cascadeOnDelete();
        });
        // Không tách lại được: chủ đề về kênh đầu tiên của shop
        DB::table('channel_topics')->update([
            'channel_id' => DB::raw('(SELECT MIN(channels.id) FROM channels WHERE channels.user_id = channel_topics.user_id)'),
        ]);
        DB::table('channel_topics')->whereNull('channel_id')->delete();
        Schema::table('channel_topics', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
            $table->dropUnique(['user_id', 'name']);
        });
        Schema::table('channel_topics', function (Blueprint $table) {
            $table->dropColumn('user_id');
            $table->unique(['channel_id', 'name']);
        });
    }
};
