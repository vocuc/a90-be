<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureChannelPlanToken;
use App\Models\Channel;
use App\Services\Channel\ChannelReviewService;
use App\Services\TikTok\TikTokStudioService;
use App\Support\HookTypes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Máy FlowKit gửi số liệu đọc từ TikTok Studio, token worker loại Điều phối (a90-fe note/so-lieu-tiktok-studio.txt mục 4). */
class ChannelStudioStatsController extends Controller
{
    public function __construct(private TikTokStudioService $studio, private ChannelReviewService $reviews) {}

    public function store(Request $request, int $channel): JsonResponse
    {
        $count = ['required', 'integer', 'min:0'];
        $rate = ['nullable', 'numeric', 'min:0', 'max:1'];
        $data = $request->validate([
            'username' => ['required', 'string', 'max:100'],
            'videos' => ['array', 'max:200'],
            'videos.*.video_id' => ['required', 'string', 'regex:/^\d{5,30}$/', 'distinct'],
            'videos.*.posted_at' => $count,
            'videos.*.caption' => ['nullable', 'string', 'max:5000'],
            'videos.*.duration' => $count,
            'videos.*.share_url' => ['nullable', 'url:https', 'max:500'],
            'videos.*.views' => $count,
            'videos.*.likes' => $count,
            'videos.*.comments' => $count,
            'videos.*.shares' => $count,
            'videos.*.saves' => $count,
            'videos.*.insight' => ['nullable', 'array'],
            'videos.*.insight.photo_count' => ['nullable', 'integer', 'min:0'],
            'videos.*.insight.play_seconds' => ['nullable', 'integer', 'min:0'],
            'videos.*.insight.avg_watch' => ['nullable', 'numeric', 'min:0', 'max:99999'],
            'videos.*.insight.finish_rate' => $rate,
            'videos.*.insight.photos_viewed' => ['nullable', 'numeric', 'min:0', 'max:999'],
            'videos.*.insight.photo_retention' => ['nullable', 'array', 'max:50'],
            'videos.*.insight.photo_retention.*' => ['numeric', 'min:0', 'max:1'],
            'videos.*.insight.new_followers' => ['nullable', 'integer', 'min:0'],
            'videos.*.insight.viewers' => ['nullable', 'integer', 'min:0'],
            'videos.*.insight.new_viewer_rate' => $rate,
            'videos.*.insight.follower_rate' => $rate,
            'videos.*.insight.sources' => ['nullable', 'array', 'max:20'],
            'videos.*.insight.sources.*' => ['numeric', 'min:0', 'max:1'],
            'videos.*.insight.search_terms' => ['nullable', 'array', 'max:20'],
            'videos.*.insight.search_terms.*.term' => ['required', 'string', 'max:200'],
            'videos.*.insight.search_terms.*.share' => ['required', 'numeric', 'min:0', 'max:1'],
            'days' => ['array', 'max:100'],
            'days.*.date' => ['required', 'date_format:Y-m-d'],
            ...array_fill_keys(array_map(fn ($f) => "days.*.{$f}", ['views', 'profile_views', 'likes', 'comments', 'shares', 'followers', 'reached']),
                ['nullable', 'integer', 'min:0']),
        ]);

        return response()->json(['data' => $this->studio->store($this->channel($request, $channel), $data)]);
    }

    /** Hook chưa biết dạng -> Claude trên máy FlowKit phân loại. */
    public function hooks(Request $request, int $channel): JsonResponse
    {
        return response()->json(['data' => [
            'types' => HookTypes::NAMES,
            'posts' => $this->reviews->untypedHooks($this->channel($request, $channel)),
        ]]);
    }

    public function saveHooks(Request $request, int $channel): JsonResponse
    {
        $data = $request->validate([
            'items' => ['required', 'array', 'max:500'],
            'items.*.post_id' => ['required', 'integer'],
            'items.*.type' => ['required', Rule::in(array_keys(HookTypes::NAMES))],
        ]);

        return response()->json(['data' => ['saved' => $this->reviews->saveHookTypes($this->channel($request, $channel), $data['items'])]]);
    }

    /** Nhãn của các bài theo mã A51 (máy FlowKit khớp bài TikTok qua "[mã]" đầu nội dung), chỉ đọc. */
    public function postLabels(Request $request, int $channel): JsonResponse
    {
        $data = $request->validate(['ids' => ['required', 'array', 'max:500'], 'ids.*' => ['integer', 'min:1']]);

        return response()->json(['data' => $this->reviews->postLabels($this->channel($request, $channel), $data['ids'])]);
    }

    /** Đọc số xong: tạo kỳ đánh giá. */
    public function review(Request $request, int $channel): JsonResponse
    {
        $review = $this->reviews->create($this->channel($request, $channel));

        return response()->json(['data' => ['id' => $review->id, 'posts' => $review->data['posts'], 'matched' => $review->data['matched']]], 201);
    }

    private function channel(Request $request, int $id): Channel
    {
        $channel = Channel::query()->with('tiktokConnection')->find($id);
        if (! $channel || ! EnsureChannelPlanToken::allowsShop($request, (int) $channel->user_id)) {
            throw new BusinessException('NOT_FOUND', 'Không tìm thấy kênh.', 404);
        }

        return $channel;
    }
}
