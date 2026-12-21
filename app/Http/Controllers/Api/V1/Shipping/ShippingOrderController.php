<?php

namespace App\Http\Controllers\Api\V1\Shipping;

use App\Enums\ShippingOrderStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\ShippingOrderResource;
use App\Models\ShippingOrder;
use App\Services\Shipping\ShippingOrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * Đơn vận chuyển GHN tạo từ ảnh chat (note/tao-don-ghn-tu-anh.txt ở repo frontend). Đơn của người khác -> 404.
 */
class ShippingOrderController extends Controller
{
    public function __construct(private ShippingOrderService $orders) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::enum(ShippingOrderStatus::class)],
            'group' => ['nullable', Rule::in(ShippingOrder::groups())], // nhóm lọc theo trạng thái GHN (ShippingOrder::GHN_GROUPS)
            'phone' => ['nullable', 'string', 'max:30'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);
        $base = ShippingOrder::query()
            ->where('user_id', $request->user()->id)
            ->when($data['phone'] ?? null, fn ($q, $phone) => $q->phoneMatches($phone));

        $orders = (clone $base)
            ->when($data['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->when($data['group'] ?? null, fn ($q, $group) => $q->inGroup($group))
            ->with('images')
            ->latest('id')
            ->paginate($data['per_page'] ?? 20);

        // Số đơn từng nhóm (theo ô tìm SĐT, không theo nhóm đang chọn) cho các tab lọc
        $counts = [];
        foreach ($base->toBase()->selectRaw('status, ghn_status, count(*) as total')->groupBy('status', 'ghn_status')->get() as $row) {
            $group = ShippingOrder::groupOf($row->status, $row->ghn_status);
            $counts[$group] = ($counts[$group] ?? 0) + (int) $row->total;
        }

        $counts = array_filter(array_map(fn ($g) => $counts[$g] ?? 0, array_combine(ShippingOrder::groups(), ShippingOrder::groups()))); // thứ tự cố định

        return ShippingOrderResource::collection($orders)->additional(['counts' => ['all' => array_sum($counts), ...$counts]]);
    }

    public function show(Request $request, int $order): ShippingOrderResource
    {
        return $this->resource($this->findOrder($request, $order));
    }

    /** Bước 1: tải 1-10 ảnh chat của 1 đơn -> đơn status reading, AI đọc ở job chạy ngầm rồi chuyển sang nháp. */
    public function parse(Request $request): JsonResponse
    {
        $data = $request->validate([
            'images' => ['required', 'array', 'min:1', 'max:'.ShippingOrder::MAX_IMAGES],
            'images.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
            'address_type' => ['required', Rule::in(ShippingOrder::ADDRESS_TYPES)],
        ], [
            'images.required' => 'Vui lòng chọn ít nhất 1 ảnh.',
            'images.max' => 'Tối đa '.ShippingOrder::MAX_IMAGES.' ảnh mỗi đơn.',
            'images.*.max' => 'Mỗi ảnh tối đa 10MB.',
            'images.*.mimes' => 'Chỉ nhận ảnh JPG, PNG hoặc WebP.',
        ]);

        $order = $this->orders->createFromImages($request->user(), $data['images'], $data['address_type']);

        return $this->resource($order)->response()->setStatusCode(201);
    }

    public function update(Request $request, int $order): ShippingOrderResource
    {
        $order = $this->findOrder($request, $order);

        return $this->resource($this->orders->update($request->user(), $order, $this->validateFields($request)));
    }

    /** Sửa đơn đã gửi GHN, chỉ khi còn chờ lấy hàng. Gửi trường nào sửa trường đó. */
    public function updateSubmitted(Request $request, int $order): ShippingOrderResource
    {
        $order = $this->findOrder($request, $order);
        $data = $this->validateFields($request, ['payment_type_id' => ['sometimes', 'required', Rule::in(ShippingOrder::PAYMENT_TYPES)]]);

        return $this->resource($this->orders->updateSubmitted($request->user(), $order, $data));
    }

    /** Huỷ đơn đã gửi GHN, chỉ khi còn chờ lấy hàng. */
    public function cancel(Request $request, int $order): ShippingOrderResource
    {
        $order = $this->findOrder($request, $order);
        $data = $request->validate(
            ['reason_code' => ['required', Rule::in(ShippingOrder::CANCEL_REASONS)]],
            ['reason_code.*' => 'Vui lòng chọn lý do huỷ đơn.'],
        );

        return $this->resource($this->orders->cancel($request->user(), $order, $data['reason_code']));
    }

    private function validateFields(Request $request, array $rules = []): array
    {
        return $request->validate([
            'address_type' => ['sometimes', Rule::in(ShippingOrder::ADDRESS_TYPES)],
            'to_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'to_phone' => ['sometimes', 'nullable', 'string', 'regex:/^0\d{9,10}$/'],
            'to_address' => ['sometimes', 'nullable', 'string', 'max:500'],
            'to_province_id' => ['sometimes', 'nullable', 'integer'],
            'to_district_id' => ['sometimes', 'nullable', 'integer'],
            'to_ward_code' => ['sometimes', 'nullable', 'string', 'max:20'],
            'item_name' => ['sometimes', 'required', 'string', 'max:500'],
            'cod_amount' => ['sometimes', 'required', 'integer', 'min:0', 'max:'.ShippingOrder::MAX_COD],
            'insurance_value' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:'.ShippingOrder::MAX_INSURANCE],
            'weight' => ['sometimes', 'required', 'integer', 'min:1', 'max:'.ShippingOrder::MAX_WEIGHT],
            'required_note' => ['sometimes', 'required', Rule::in(ShippingOrder::REQUIRED_NOTES)],
            'payment_type_id' => ['sometimes', 'nullable', Rule::in(ShippingOrder::PAYMENT_TYPES)],
            'note' => ['sometimes', 'nullable', 'string', 'max:2000'],
            ...$rules,
        ], [
            'to_phone.regex' => 'Số điện thoại không hợp lệ (10-11 số, bắt đầu bằng 0).',
            'item_name.required' => 'Vui lòng nhập tên sản phẩm.',
            'cod_amount.max' => 'Tiền thu hộ tối đa 50.000.000đ.',
            'insurance_value.max' => 'Giá trị hàng hoá tối đa 5.000.000đ.',
            'weight.max' => 'Khối lượng phải dưới 20kg.',
        ]);
    }

    /** Bước 5: gửi GHN, bắt buộc chọn ai trả ship (1 = shop, 2 = khách). */
    public function submit(Request $request, int $order): ShippingOrderResource
    {
        $order = $this->findOrder($request, $order);
        $data = $request->validate(
            ['payment_type_id' => ['required', Rule::in(ShippingOrder::PAYMENT_TYPES)]],
            ['payment_type_id.required' => 'Vui lòng chọn ai trả phí ship.'],
        );

        return $this->resource($this->orders->submit($request->user(), $order, (int) $data['payment_type_id']));
    }

    /** Xếp hàng lấy lại trạng thái, tiền thu hộ, phí ship từ GHN cho mọi đơn đã gửi, trừ đơn đã giao / đã hoàn / đã huỷ. */
    public function syncStatuses(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->orders->startSync($request->user())], 202);
    }

    /** Tiến độ lượt cập nhật (null = không có lượt nào gần đây). */
    public function syncProgress(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->orders->syncProgress($request->user()->id)]);
    }

    public function destroy(Request $request, int $order): Response
    {
        $this->orders->delete($this->findOrder($request, $order));

        return response()->noContent();
    }

    private function findOrder(Request $request, int $id): ShippingOrder
    {
        return ShippingOrder::query()->where('user_id', $request->user()->id)->findOrFail($id);
    }

    private function resource(ShippingOrder $order): ShippingOrderResource
    {
        return new ShippingOrderResource($order->fresh('images'));
    }
}
