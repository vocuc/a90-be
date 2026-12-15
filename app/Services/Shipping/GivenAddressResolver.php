<?php

namespace App\Services\Shipping;

use Illuminate\Support\Facades\Log;

/** Địa chỉ worker (skill /doc-don-ghn) đã tra sẵn: chỉ kiểm tra lại id với danh mục GHN. */
class GivenAddressResolver implements ShippingAddressResolver
{
    /** @param  array|null  $location  {address_type, province_id, district_id, ward_code, street} */
    public function __construct(private ?array $location) {}

    public function resolve(GhnCatalog $catalog, string $addressType, array $address, bool $strong = false): ?array
    {
        // Không có model mạnh hơn để tra lại
        if (! $this->location || $strong) {
            return null;
        }
        try {
            $found = $catalog->pick($this->location, $error);
        } catch (GhnException $e) {
            $error = $e->getMessage();
        }
        if ($error) {
            Log::warning('Worker address rejected', ['error' => $error]);

            return null;
        }

        return $found;
    }
}
