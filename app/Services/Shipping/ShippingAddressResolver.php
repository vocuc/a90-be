<?php

namespace App\Services\Shipping;

/**
 * Xác định tỉnh / quận / phường khi địa chỉ khách ghi không khớp chắc chắn với danh mục GHN
 * (thiếu tỉnh, sai chính tả, tên cũ, chỉ ghi địa danh "gần chợ..."). Cấp nào không chắc -> null; không xác định được gì -> null.
 */
interface ShippingAddressResolver
{
    /**
     * @param  string  $addressType  loại địa chỉ người dùng đang chọn (old | new), kết quả có thể là loại kia
     * @param  array{street?: ?string, ward?: ?string, district?: ?string, province?: ?string, raw_address?: ?string}  $address
     * @param  bool  $strong  tra lại bằng model mạnh hơn khi lần đầu còn trống phường
     * @return array{address_type: string, street: ?string, province: ?array, district: ?array, ward: ?array}|null mục lấy từ danh mục GHN
     */
    public function resolve(GhnCatalog $catalog, string $addressType, array $address, bool $strong = false): ?array;
}
