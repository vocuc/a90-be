<?php

namespace App\Http\Controllers\Api\V1\Creator;

use App\Http\Controllers\Controller;
use App\Models\CoverTemplate;
use App\Models\SocialPost;
use App\Services\Social\SocialPostService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Trang Mẫu bìa của shop (/creator/cover-templates), dùng chung mọi kênh (a90-fe note/mau-bia.txt mục 3).
 */
class CoverTemplateController extends Controller
{
    /** Hướng dẫn ngắn cho chủ shop ở trang tạo bài tay (guide của PostSamples viết cho lệnh lập kế hoạch). */
    private const GUIDES = [
        'top_n' => 'Mỗi ảnh 1 mẫu khác nhau, #1 trước. Chữ từng ảnh: "#k " + kiểu giày + lý do ngắn (vd "#1 Cao gót mũi nhọn, sang chảnh").',
    ];

    private const TEXT_PREFIX = ['top_n' => '#{k} '];

    /**
     * -> { templates, layouts: { key: { name, description, fields, background, accent, default_accent } }, samples: { key: tên },
     *      post_types: dạng bài cho bài tạo tay [{ key (anh_thuong = sample_key null), name, guide, min, max }] }
     */
    public function index(Request $request): JsonResponse
    {
        // Bìa chiếm 1 slide: ảnh slide tối đa MAX_IMAGES - 1
        $maxSlides = SocialPost::MAX_IMAGES - 1;
        // text_prefix: chữ điền sẵn ở ô chữ từng ảnh ({k} = số thứ tự ảnh)
        $postTypes = [['key' => CoverTemplate::SAMPLE_PLAIN, 'name' => 'Ảnh thường', 'guide' => 'Bìa in hook + các ảnh đã chọn, chữ từng ảnh tuỳ ý.',
            'min' => 1, 'max' => $maxSlides, 'text_prefix' => null]];
        foreach (SocialPostService::manualSamples() as $key => $s) {
            $postTypes[] = ['key' => $key, 'name' => $s['name'], 'guide' => self::GUIDES[$key] ?? '', 'min' => $s['slides']['min'],
                'max' => min($s['slides']['max'], $maxSlides), 'text_prefix' => self::TEXT_PREFIX[$key] ?? null];
        }

        return response()->json(['data' => [
            'templates' => $request->user()->coverTemplates()->orderBy('id')->get()->map->toApi()->values(),
            'layouts' => CoverTemplate::LAYOUTS,
            'samples' => CoverTemplate::sampleOptions(),
            'post_types' => $postTypes,
        ]]);
    }

    /** { name, layout, label?, subtitle?, accent?, sample_keys? } -> 201 { data: template } */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(CoverTemplate::rules(), $this->messages());
        $this->checkBackground($request, $data);
        $template = $request->user()->coverTemplates()->create(CoverTemplate::clean($data));

        return response()->json(['data' => $template->toApi()], 201);
    }

    public function update(Request $request, int $template): JsonResponse
    {
        $model = $request->user()->coverTemplates()->findOrFail($template);
        $data = $request->validate(CoverTemplate::rules(partial: true), $this->messages());
        $this->checkBackground($request, $data);
        $model->update(CoverTemplate::clean($data, $model));

        return response()->json(['data' => $model->refresh()->toApi()]);
    }

    /** Xoá mẫu: bài đã tạo giữ bản chụp. -> 204 */
    public function destroy(Request $request, int $template): Response
    {
        $request->user()->coverTemplates()->findOrFail($template)->delete();

        return response()->noContent();
    }

    /** Ảnh nền xem trước: chỉ nhận ảnh tải lên trong thư mục của chính shop. */
    private function checkBackground(Request $request, array $data): void
    {
        $path = $data['background_path'] ?? null;
        if ($path !== null && ! SocialPostService::ownsCoverUpload($request->user(), $path)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['background_path' => 'Ảnh nền không hợp lệ, tải lại.']);
        }
    }

    private function messages(): array
    {
        return [
            'label.max' => 'Nhãn tối đa '.CoverTemplate::LABEL_MAX.' ký tự.',
            'subtitle.max' => 'Dòng phụ tối đa '.CoverTemplate::SUBTITLE_MAX.' ký tự.',
            'accent.regex' => 'Màu dạng #RRGGBB.',
            'text_color.regex' => 'Màu dạng #RRGGBB.',
            'key_color.regex' => 'Màu dạng #RRGGBB.',
            'text_scale.between' => 'Cỡ chữ từ '.CoverTemplate::TEXT_SCALE_MIN.' đến '.CoverTemplate::TEXT_SCALE_MAX.'%.',
            'accent_opacity.between' => 'Độ đậm khung từ '.CoverTemplate::OPACITY_MIN.' đến 100%.',
        ];
    }
}
