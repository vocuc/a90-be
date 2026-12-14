<?php

namespace App\Services\Shipping;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Gọi API GHN bằng token + ShopId của một shop (https://developer.ghn.vn).
 * Lỗi phía GHN (code != 200, không kết nối được) -> GhnException mang lời báo của GHN.
 */
class GhnClient
{
    private const ORDER_CONCURRENCY = 10;

    private const CONNECTION_ERROR = 'Không kết nối được GHN, vui lòng thử lại sau.';

    public function __construct(private string $token, private int $shopId) {}

    /**
     * Các shop của token (kiểm tra token + ShopId trước khi lưu cài đặt).
     *
     * @return int[] id các shop
     */
    public function shopIds(): array
    {
        $data = $this->call('post', 'v2/shop/all', ['offset' => 0, 'limit' => 200], withShop: false);

        return array_map(fn ($shop) => (int) $shop['_id'], $data['shops'] ?? []);
    }

    /**
     * Danh mục tỉnh: old -> ProvinceID / ProvinceName, new (2 cấp, từ 01/07/2025) -> _id / name.
     *
     * @return array<int, array{id: int, name: string, aliases: string[]}>
     */
    public function provinces(string $addressType): array
    {
        if ($addressType === 'new') {
            return array_map(fn ($p) => ['id' => (int) $p['_id'], 'name' => $p['name'], 'aliases' => $p['extension_names'] ?? []],
                $this->call('get', 'v3/master-data/province/all', ['offset' => 0, 'limit' => 200]) ?? []);
        }

        return array_map(fn ($p) => ['id' => (int) $p['ProvinceID'], 'name' => $p['ProvinceName'], 'aliases' => $p['NameExtension'] ?? []],
            $this->call('get', 'master-data/province') ?? []);
    }

    /** @return array<int, array{id: int, name: string, aliases: string[]}> (chỉ địa chỉ cũ) */
    public function districts(int $provinceId): array
    {
        return array_map(fn ($d) => ['id' => (int) $d['DistrictID'], 'name' => $d['DistrictName'], 'aliases' => $d['NameExtension'] ?? []],
            $this->call('get', 'master-data/district', ['province_id' => $provinceId]) ?? []);
    }

    /** @return array<int, array{code: string, name: string, aliases: string[]}> phường theo quận (địa chỉ cũ) */
    public function wardsByDistrict(int $districtId): array
    {
        return array_map(fn ($w) => ['code' => (string) $w['WardCode'], 'name' => $w['WardName'], 'aliases' => $w['NameExtension'] ?? []],
            $this->call('get', 'master-data/ward', ['district_id' => $districtId]) ?? []);
    }

    /** @return array<int, array{code: string, name: string, aliases: string[]}> phường theo tỉnh (địa chỉ mới) */
    public function wardsByProvince(int $provinceId): array
    {
        // GHN giới hạn 200 phường / lần, tỉnh lớn có hơn 200 phường -> lấy tới khi hết
        $wards = [];
        for ($offset = 0; ; $offset += 200) {
            $page = $this->call('get', 'v3/master-data/ward/all-by-province-id',
                ['province_id' => $provinceId, 'offset' => $offset, 'limit' => 200]) ?? [];
            foreach ($page as $w) {
                $wards[] = ['code' => (string) $w['_id'], 'name' => $w['name'], 'aliases' => $w['extension_names'] ?? []];
            }
            if (count($page) < 200) {
                return $wards;
            }
        }
    }

    /**
     * Tạo đơn (POST v2/shipping-order/create).
     *
     * @return array{order_code: string, total_fee: int|null, expected_delivery_time: string|null}
     */
    public function createOrder(array $payload): array
    {
        $data = $this->call('post', 'v2/shipping-order/create', $payload);

        return [
            'order_code' => (string) $data['order_code'],
            'total_fee' => isset($data['total_fee']) ? (int) $data['total_fee'] : null,
            'expected_delivery_time' => $data['expected_delivery_time'] ?? null,
        ];
    }

    /**
     * Sửa đơn đã tạo (POST v2/shipping-order/update): chỉ gửi các trường cần đổi. Tiền thu hộ phải đổi bằng
     * updateCod, gửi ở đây GHN đòi OTP.
     */
    public function updateOrder(string $orderCode, array $changes): void
    {
        $this->call('post', 'v2/shipping-order/update', ['order_code' => $orderCode, ...$changes]);
    }

    /** Đổi tiền thu hộ (POST v2/shipping-order/updateCOD). */
    public function updateCod(string $orderCode, int $codAmount): void
    {
        $this->call('post', 'v2/shipping-order/updateCOD', ['order_code' => $orderCode, 'cod_amount' => $codAmount]);
    }

    /** Huỷ đơn chưa lấy hàng (POST v2/switch-status/cancel). GHN trả 200 kèm result = false khi không cho huỷ. */
    public function cancelOrder(string $orderCode, string $reasonCode): void
    {
        $data = $this->call('post', 'v2/switch-status/cancel', ['order_codes' => [$orderCode], 'reason_code' => $reasonCode]);

        if (($data[0]['result'] ?? false) !== true) {
            throw new GhnException($data[0]['message'] ?? 'GHN không cho huỷ đơn này.');
        }
    }

    /** Trạng thái hiện tại của 1 đơn. */
    public function currentStatus(string $orderCode): string
    {
        $result = $this->orderDetails([$orderCode])[$orderCode];

        return $result instanceof GhnException ? throw $result : $result['status'];
    }

    /**
     * Phí ship và ngày giao dự kiến hiện tại của đơn (đổi theo địa chỉ, khối lượng).
     * total_fee = null: GHN chưa có phí.
     *
     * @return array{total_fee: int|null, expected_delivery_time: string|null}
     */
    public function feeAndLeadtime(string $orderCode): array
    {
        $fee = $this->call('get', 'v2/shipping-order/soc', ['order_code' => $orderCode]);
        $detail = $this->call('get', 'v2/shipping-order/detail', ['order_code' => $orderCode]);

        return [
            'total_fee' => $this->totalFee($fee),
            'expected_delivery_time' => $detail['leadtime'] ?? null,
        ];
    }

    /**
     * Trạng thái và tiền thu hộ hiện tại của nhiều đơn (GET v2/shipping-order/detail).
     *
     * @param  string[]  $orderCodes
     * @return array<string, array{status: string, cod_amount: int|null}|GhnException> theo mã đơn, lỗi riêng của đơn nào nằm ở đơn đó
     */
    public function orderDetails(array $orderCodes): array
    {
        return $this->getForOrders('v2/shipping-order/detail', $orderCodes, fn (?array $data) => [
            'status' => (string) ($data['status'] ?? throw new GhnException('GHN không trả về trạng thái đơn.')),
            'cod_amount' => isset($data['cod_amount']) ? (int) $data['cod_amount'] : null,
        ]);
    }

    /**
     * Phí ship hiện tại của nhiều đơn (GET v2/shipping-order/soc), null = GHN chưa có phí.
     *
     * @param  string[]  $orderCodes
     * @return array<string, int|null|GhnException>
     */
    public function orderFees(array $orderCodes): array
    {
        return $this->getForOrders('v2/shipping-order/soc', $orderCodes, $this->totalFee(...));
    }

    /** GHN bỏ trường total khi chưa có phí (vd vừa sửa đơn xong): coi là chưa biết, không phải miễn phí ship. */
    private function totalFee(?array $soc): ?int
    {
        return (int) ($soc['detail']['total'] ?? 0) ?: null;
    }

    /**
     * GHN chỉ nhận 1 mã đơn mỗi lần nên gọi song song theo nhóm.
     *
     * @param  string[]  $orderCodes
     * @param  callable(?array): mixed  $parse  đọc phần data của mỗi đơn
     * @return array<string, mixed> mã đơn -> kết quả của $parse hoặc GhnException
     */
    private function getForOrders(string $path, array $orderCodes, callable $parse): array
    {
        $results = [];
        foreach (array_chunk($orderCodes, self::ORDER_CONCURRENCY) as $chunk) {
            $responses = Http::pool(fn (Pool $pool) => array_map(
                fn (string $code) => $this->request(true, $pool->as($code))->get($path, ['order_code' => $code]),
                $chunk,
            ));

            foreach ($responses as $code => $response) {
                try {
                    // Http::pool trả về exception khi không kết nối được
                    $results[$code] = $response instanceof Response
                        ? $parse($this->data($response))
                        : new GhnException(self::CONNECTION_ERROR);
                } catch (GhnException $e) {
                    $results[$code] = $e;
                }
            }
        }

        return $results;
    }

    private function call(string $method, string $path, array $params = [], bool $withShop = true): mixed
    {
        try {
            $response = $this->request($withShop)->{$method}($path, $params);
        } catch (ConnectionException) {
            throw new GhnException(self::CONNECTION_ERROR);
        }

        return $this->data($response);
    }

    private function data(Response $response): mixed
    {
        $body = $response->json();
        if (! $response->successful() || ($body['code'] ?? null) !== 200) {
            $message = $body['message_display'] ?? $body['message'] ?? 'GHN không phản hồi, vui lòng thử lại sau.';

            throw new GhnException(
                // "Lỗi gọi API: corev2_tenant_order_detail - Đơn hàng không tồn tại": chỉ phần sau dấu - là lời báo
                preg_replace('/^Lỗi gọi API: \S+ - /u', '', $message),
                $response->status(),
                $body['code_message'] ?? null,
            );
        }

        return $body['data'] ?? null;
    }

    private function request(bool $withShop, ?PendingRequest $request = null): PendingRequest
    {
        return ($request ?? Http::createPendingRequest())
            ->baseUrl(config('services.ghn.base_url'))
            ->timeout(config('services.ghn.timeout'))
            ->acceptJson()
            ->withHeaders(array_filter([
                'Token' => $this->token,
                'ShopId' => $withShop ? (string) $this->shopId : null,
            ]));
    }
}
