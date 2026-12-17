<?php

namespace App\Http\Controllers\Api\V1\Creator;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\Channel;
use App\Models\ChannelReview;
use App\Models\TikTokVideo;
use App\Services\Channel\ChannelReviewService;
use App\Services\TikTok\TikTokConnectionService;
use App\Services\TikTok\TikTokStatsService;
use App\Services\TikTok\TikTokStudioService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Ô "Số liệu TikTok" ở trang kênh (a90-fe note/test-san-pham-moi.txt mục 2, 3).
 * Luồng: authorize -> TikTok -> trang frontend /mxh/tiktok/author?code=&state= -> callback -> quay về trang kênh.
 */
class ChannelTikTokController extends Controller
{
    /** Giây. Kênh đăng nhiều bài phải đọc nhiều trang TikTok. */
    private const SYNC_TIME_LIMIT = 120;

    public function __construct(private TikTokConnectionService $connections, private TikTokStatsService $stats) {}

    public function show(Request $request, int $channel): JsonResponse
    {
        return $this->response($this->find($request, $channel));
    }

    /** -> { url } để frontend chuyển window.location sang TikTok. */
    public function authorizeUrl(Request $request, int $channel): JsonResponse
    {
        return response()->json(['data' => ['url' => $this->connections->authorizeUrl($request->user(), $this->find($request, $channel))]]);
    }

    /** -> { status: connected | error, reason, channel_id } (luôn 200, frontend hiện thông báo theo reason). */
    public function callback(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['nullable', 'string', 'max:2000'],
            'state' => ['nullable', 'string', 'max:200'],
            'error' => ['nullable', 'string', 'max:100'],
        ]);

        return response()->json(['data' => $this->connections->callback($request->user(), $data)]);
    }

    /** Nút "Đọc ngay". */
    public function sync(Request $request, int $channel): JsonResponse
    {
        $channel = $this->find($request, $channel);
        $connection = $channel->tiktokConnection ?? throw BusinessException::tiktokNotConnected();
        set_time_limit(self::SYNC_TIME_LIMIT);
        $this->stats->sync($connection);

        return $this->response($channel->refresh());
    }

    /** Danh sách bài trong TIKTOK_STATS_DAYS ngày kèm view / like / bình luận / share, cả bài không khớp bài A51. */
    public function videos(Request $request, int $channel): JsonResponse
    {
        $data = $request->validate([
            'sort' => ['nullable', 'in:newest,views'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);
        $connection = $this->find($request, $channel)->tiktokConnection ?? throw BusinessException::tiktokNotConnected();
        $page = $this->stats->videos($connection, $data['sort'] ?? 'newest', (int) ($data['per_page'] ?? 20));

        return response()->json([
            'data' => $page->getCollection()->map(fn (TikTokVideo $v) => [
                'id' => $v->id,
                'social_post_id' => $v->social_post_id,
                'caption' => $v->caption,
                'is_photo' => $v->duration === 0,
                'share_url' => $v->share_url,
                'posted_at' => $v->posted_at,
                'views' => (int) $v->view_count,
                'likes' => (int) $v->like_count,
                'comments' => (int) $v->comment_count,
                'shares' => (int) $v->share_count,
                'saves' => $v->save_count, // null trở xuống: chưa đọc TikTok Studio
                'avg_watch' => $v->insight?->avg_watch,
                'finish_rate' => $v->insight?->finish_rate,
                'search_rate' => $v->insight?->sources['Search'] ?? null,
            ]),
            'totals' => $this->stats->totals($connection),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    /** Phân tích bài trong N ngày theo dạng bài / mẫu bìa / chủ đề / giờ + từ khoá ra view (note/so-lieu-tiktok-studio.txt). */
    public function analysis(Request $request, int $channel, TikTokStudioService $studio): JsonResponse
    {
        $data = $request->validate(['days' => ['nullable', 'integer', 'in:7,15,30,60']]);
        $connection = $this->find($request, $channel)->tiktokConnection ?? throw BusinessException::tiktokNotConnected();

        return response()->json(['data' => $studio->analysis($connection, (int) ($data['days'] ?? 30))]);
    }

    /** Kỳ đánh giá gần nhất, null: chưa có (note/so-lieu-tiktok-studio.txt mục 6). */
    public function review(Request $request, int $channel): JsonResponse
    {
        return $this->reviewResponse(ChannelReview::query()->where('channel_id', $this->find($request, $channel)->id)->latest('id')->first());
    }

    public function decideReview(Request $request, int $channel, int $review, string $decision, ChannelReviewService $reviews): JsonResponse
    {
        $channel = $this->find($request, $channel);
        $model = ChannelReview::query()->where('channel_id', $channel->id)->find($review)
            ?? throw new BusinessException('NOT_FOUND', 'Không tìm thấy kỳ đánh giá.', 404);

        return $this->reviewResponse($reviews->decide($channel, $model, $decision === 'approve'));
    }

    private function reviewResponse(?ChannelReview $r): JsonResponse
    {
        return response()->json(['data' => $r ? ['id' => $r->id, 'status' => $r->status, 'created_at' => $r->created_at, ...$r->data] : null]);
    }

    public function destroy(Request $request, int $channel): Response
    {
        $this->connections->disconnect($request->user(), $this->find($request, $channel));

        return response()->noContent();
    }

    private function find(Request $request, int $id): Channel
    {
        return $request->user()->channels()->with('tiktokConnection')->find($id)
            ?? throw new BusinessException('NOT_FOUND', 'Không tìm thấy kênh.', 404);
    }

    /** data null: chưa kết nối. */
    private function response(Channel $channel): JsonResponse
    {
        $c = $channel->tiktokConnection;

        return response()->json(['data' => $c ? [
            'status' => $c->status,
            'display_name' => $c->display_name,
            'username' => $c->username,
            'avatar_url' => $c->avatar_url,
            'connected_at' => $c->connected_at,
            'last_synced_at' => $c->last_synced_at,
            'has_error' => (bool) $c->last_error,
            'stats' => $this->stats->summary($c),
        ] : null]);
    }
}
