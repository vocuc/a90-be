<?php

namespace App\Http\Controllers\Api\V1\Creator;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductVideo;
use App\Services\AuditLogger;
use App\Services\MediaStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Video của sản phẩm (trang Tài nguyên sản phẩm, tab Video; 2026-12-08). Sản phẩm của mình hoặc được chia sẻ; mỗi tài
 * khoản chỉ thấy / xoá video của chính mình.
 *   GET    /creator/products/{id}/videos?channel=<id|none>&page=&per_page=  -> { data: Video[], meta }
 *   POST   /creator/products/{id}/videos (multipart) video, thumb?, duration?, channel_id? -> 201 { data: Video }
 *   DELETE /creator/products/{id}/videos/{videoId}                        -> 204
 * Video: mp4 / mov, tối đa ProductVideo::MAX_SIZE_KB. thumb: ảnh bìa trình duyệt cắt từ video (không bắt buộc).
 */
class ProductVideoController extends Controller
{
    public function __construct(private MediaStorage $media) {}

    public function index(Request $request, int $product): JsonResponse
    {
        $product = $this->product($request, $product);
        $data = $request->validate([
            'channel' => ['nullable', 'string', 'regex:/^(\d+|none)$/'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);
        $channel = $data['channel'] ?? null;

        $page = ProductVideo::query()
            ->where('user_id', $request->user()->id)
            ->where('product_id', $product->id)
            ->when($channel === 'none', fn ($q) => $q->whereNull('channel_id'))
            ->when($channel !== null && $channel !== 'none', fn ($q) => $q->where('channel_id', (int) $channel))
            ->with('channel:id,name')
            ->latest('id')
            ->paginate($data['per_page'] ?? 20);

        return response()->json([
            'data' => $page->getCollection()->map(fn (ProductVideo $v) => $this->item($v))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function store(Request $request, int $product, AuditLogger $audit): JsonResponse
    {
        $product = $this->product($request, $product);
        $user = $request->user();
        $data = $request->validate([
            'video' => ['required', 'file', 'mimetypes:video/mp4,video/quicktime', 'max:'.ProductVideo::MAX_SIZE_KB],
            'thumb' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'duration' => ['nullable', 'numeric', 'min:0', 'max:86400'],
            'channel_id' => ['nullable', 'integer', Rule::exists('channels', 'id')->where('user_id', $user->id)],
        ], [
            'video.mimetypes' => 'Chỉ nhận video mp4 hoặc mov.',
            'video.max' => 'Video tối đa '.(ProductVideo::MAX_SIZE_KB / 1024).' MB.',
        ]);

        $file = $request->file('video');
        $dir = "products/{$product->id}/videos";
        // Ghi luồng (không đọc cả file vào bộ nhớ): video có thể vài trăm MB
        $path = $this->media->disk()->putFileAs($dir, $file, Str::uuid().'.'.($file->extension() ?: 'mp4'));
        $thumb = $request->hasFile('thumb') ? $this->media->storeOptimizedImage($request->file('thumb'), $dir, [600])[0] : null;

        $video = DB::transaction(function () use ($user, $product, $data, $file, $path, $thumb, $audit) {
            $video = ProductVideo::query()->create([
                'user_id' => $user->id,
                'product_id' => $product->id,
                'channel_id' => $data['channel_id'] ?? null,
                'source' => ProductVideo::SOURCE_SHOP,
                'path' => $path,
                'thumb_path' => $thumb,
                'mime' => $file->getMimeType() ?: 'video/mp4',
                'size_bytes' => $file->getSize(),
                'duration_seconds' => isset($data['duration']) ? (int) round((float) $data['duration']) : null,
                'original_name' => Str::limit($file->getClientOriginalName(), 250, ''),
            ]);
            $audit->log('product_video.upload', $video, ['product_id' => $product->id], $user->id);

            return $video;
        });

        return response()->json(['data' => $this->item($video->load('channel:id,name'))], 201);
    }

    public function destroy(Request $request, int $product, int $video, AuditLogger $audit): Response
    {
        $product = $this->product($request, $product);
        $video = ProductVideo::query()->where('user_id', $request->user()->id)->where('product_id', $product->id)->findOrFail($video);
        $audit->log('product_video.delete', $video, ['product_id' => $product->id], $request->user()->id);
        $video->delete();
        $this->media->delete($video->path);
        $this->media->delete($video->thumb_path);

        return response()->noContent();
    }

    private function product(Request $request, int $id): Product
    {
        return Product::query()->accessibleBy($request->user())->findOrFail($id);
    }

    private function item(ProductVideo $v): array
    {
        $name = $v->original_name ?: 'video-'.$v->id.'.mp4';

        return [
            'id' => $v->id,
            'source' => $v->source,
            'channel' => $v->channel ? ['id' => $v->channel->id, 'name' => $v->channel->name] : null,
            'url' => $this->media->url($v->path),
            'download_url' => $this->media->url($v->path, str_replace('"', '', $name)),
            'thumb_url' => $this->media->url($v->thumb_path),
            'mime' => $v->mime,
            'size_bytes' => $v->size_bytes,
            'duration_seconds' => $v->duration_seconds,
            'original_name' => $v->original_name,
            'created_at' => $v->created_at,
        ];
    }
}
