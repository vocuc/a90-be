<?php

namespace Tests\Feature;

use App\Jobs\ReadShippingOrderImages;
use App\Jobs\SyncShippingOrder;
use App\Models\ShippingOrder;
use App\Models\User;
use App\Services\Shipping\AddressJobService;
use App\Services\Shipping\GhnCatalog;
use App\Services\Shipping\ShippingAddressResolver;
use App\Services\Shipping\ShippingOrderReader;
use App\Services\Shipping\ShippingOrderService;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class ShippingOrderTest extends TestCase
{
    private const GHN = 'https://online-gateway.ghn.vn/shiip/public-api/';

    /** Kết quả AI giả trả về cho lần đọc ảnh tiếp theo (null = AI không đọc được). */
    private ?array $aiResult = null;

    /** @var array<int, array> ảnh AI giả đã nhận */
    private array $aiCalls = [];

    /** Kết quả tra địa chỉ giả (null = không xác định được). */
    private ?array $resolved = null;

    /** Kết quả giả của lần tra bằng model mạnh. */
    private ?array $strongResolved = null;

    /** @var bool[] các lần tra, true = model mạnh */
    private array $resolveStrong = [];

    /** @var array<int, array> địa chỉ đã đem đi tra */
    private array $resolveCalls = [];

    /** Trạng thái GHN giả trả về cho đơn. */
    private string $ghnStatus = 'delivering';

    /** @var int[] phí ship GHN giả trả về lần lượt, hết thì 41000 (0 = GHN bỏ trường total). */
    private array $ghnFees = [];

    /** Tiền thu hộ GHN giả trả về (null = không có trường này). */
    private ?int $ghnCod = null;

    /** GHN giả từ chối đổi tiền thu hộ. */
    private bool $codRejected = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(ShippingAddressResolver::class, new class($this) implements ShippingAddressResolver
        {
            public function __construct(private ShippingOrderTest $test) {}

            public function resolve(GhnCatalog $catalog, string $addressType, array $address, bool $strong = false): ?array
            {
                return $this->test->fakeResolve($address, $strong);
            }
        });

        $this->app->instance(ShippingOrderReader::class, new class($this) implements ShippingOrderReader
        {
            public function __construct(private ShippingOrderTest $test) {}

            public function read(array $images): ?array
            {
                return $this->test->fakeRead($images);
            }
        });

        Http::fake([
            self::GHN.'v2/shop/all' => fn (Request $r) => $r->header('Token')[0] === 'good-token'
                ? Http::response(['code' => 200, 'data' => ['shops' => [['_id' => 885, 'name' => 'Shop A']]]])
                : Http::response(['code' => 401, 'message' => 'Token is not valid!'], 401),
            self::GHN.'master-data/province' => Http::response(['code' => 200, 'data' => [
                ['ProvinceID' => 202, 'ProvinceName' => 'Hồ Chí Minh', 'NameExtension' => ['TP.HCM', 'Sài Gòn']],
                ['ProvinceID' => 201, 'ProvinceName' => 'Hà Nội'],
            ]]),
            self::GHN.'master-data/district*' => Http::response(['code' => 200, 'data' => [
                ['DistrictID' => 1442, 'DistrictName' => 'Quận 1'],
                ['DistrictID' => 1443, 'DistrictName' => 'Quận 2'],
            ]]),
            self::GHN.'master-data/ward*' => Http::response(['code' => 200, 'data' => [
                ['WardCode' => '20101', 'WardName' => 'Phường Bến Nghé'],
                ['WardCode' => '20102', 'WardName' => 'Phường Bến Thành'],
            ]]),
            self::GHN.'v3/master-data/province/all*' => Http::response(['code' => 200, 'data' => [
                ['_id' => 1000001, 'name' => 'Hồ Chí Minh', 'extension_names' => ['tp.hồ chí minh', 'hcm']],
            ]]),
            self::GHN.'v3/master-data/ward/all-by-province-id*' => Http::response(['code' => 200, 'data' => [
                ['_id' => 1003001, 'name' => 'Phường Sài Gòn', 'extension_names' => []],
            ]]),
            self::GHN.'v2/shipping-order/detail*' => fn (Request $r) => str_contains($r->url(), 'BAD')
                ? Http::response(['code' => 400, 'message' => 'Không tìm thấy đơn'], 400)
                : Http::response(['code' => 200, 'data' => ['status' => $this->ghnStatus, 'leadtime' => '2026-10-25T16:59:59Z',
                    ...($this->ghnCod === null ? [] : ['cod_amount' => $this->ghnCod])]]),
            self::GHN.'v2/shipping-order/soc*' => function () {
                $fee = array_shift($this->ghnFees) ?? 41000;

                return Http::response(['code' => 200, 'data' => ['detail' => ['main_service' => $fee, ...($fee ? ['total' => $fee] : [])]]]);
            },
            self::GHN.'v2/shipping-order/update' => fn (Request $r) => ($r['to_phone'] ?? null) === '0999999999'
                ? Http::response(['code' => 400, 'message' => 'Số điện thoại không hợp lệ'], 400)
                : Http::response(['code' => 200, 'data' => null]),
            self::GHN.'v2/shipping-order/updateCOD' => fn () => $this->codRejected
                ? Http::response(['code' => 400, 'message' => 'Lỗi gọi API: corev2_tenant_order_update - Đơn hàng không cho phép đổi COD'], 400)
                : Http::response(['code' => 200, 'data' => null]),
            self::GHN.'v2/switch-status/cancel' => fn (Request $r) => Http::response(['code' => 200, 'data' => [
                str_contains($r['order_codes'][0], 'LATE')
                    ? ['order_code' => $r['order_codes'][0], 'result' => false, 'message' => 'Không được phép cập nhật picked => cancel']
                    : ['order_code' => $r['order_codes'][0], 'result' => true, 'message' => 'OK'],
            ]]),
            self::GHN.'v2/shipping-order/create' => fn (Request $r) => $r['to_phone'] === '0999999999'
                ? Http::response(['code' => 400, 'message' => 'Số điện thoại không hợp lệ', 'code_message' => 'PHONE_INVALID'], 400)
                : Http::response(['code' => 200, 'data' => [
                    'order_code' => 'GHN123', 'total_fee' => 33000, 'expected_delivery_time' => '2026-10-20T16:59:59Z',
                ]]),
        ]);
    }

    public function fakeRead(array $images): ?array
    {
        $this->aiCalls[] = $images;

        return $this->aiResult;
    }

    public function fakeResolve(array $address, bool $strong): ?array
    {
        $this->resolveCalls[] = $address;
        $this->resolveStrong[] = $strong;

        return $strong ? $this->strongResolved : $this->resolved;
    }

    // ---- Helpers ----

    private function connectedCreator(): User
    {
        $user = $this->creator();
        $user->creatorProfile->update(['ghn_token' => 'good-token', 'ghn_shop_id' => 885]);

        return $user->fresh();
    }

    private function parse(User $user, string $addressType = 'old', int $images = 2): TestResponse
    {
        return $this->actingAs($user)->post('/api/v1/creator/shipping-orders/parse', [
            'address_type' => $addressType,
            'images' => array_map(fn ($i) => UploadedFile::fake()->image("chat{$i}.png", 400, 800), range(1, $images)),
        ], ['Accept' => 'application/json']);
    }

    private function aiOrder(array $extra = []): array
    {
        return array_merge([
            'to_name' => 'Nguyễn Văn A',
            'to_phone' => '+84 912 345 678',
            'street' => '12 Lê Lợi',
            'ward' => 'P. Bến Nghé',
            'district' => 'Q1',
            'province' => 'TP. HCM',
            'raw_address' => '12 Lê Lợi, P. Bến Nghé, Q1, TP. HCM',
            'cod_amount' => 350000,
            'note' => 'Gọi trước khi giao',
            'low_confidence_fields' => ['cod_amount', 'note'],
        ], $extra);
    }

    // ---- Cài đặt GHN ----

    public function test_settings_are_verified_with_ghn_and_token_is_never_returned(): void
    {
        $user = $this->creator();

        $this->actingAs($user)->getJson('/api/v1/creator/shipping/ghn-settings')
            ->assertOk()->assertJson(['data' => ['shop_id' => null, 'has_token' => false]]);

        $this->putJson('/api/v1/creator/shipping/ghn-settings', ['token' => 'bad-token', 'shop_id' => 885])
            ->assertStatus(422)->assertJsonValidationErrors('token');
        $this->putJson('/api/v1/creator/shipping/ghn-settings', ['token' => 'good-token', 'shop_id' => 1])
            ->assertStatus(422)->assertJsonValidationErrors('shop_id');

        $this->putJson('/api/v1/creator/shipping/ghn-settings', ['token' => 'good-token', 'shop_id' => 885])
            ->assertOk()
            ->assertExactJson(['data' => ['shop_id' => 885, 'has_token' => true, 'token_last4' => 'oken']]);

        $this->assertSame('good-token', $user->creatorProfile->fresh()->ghn_token);
        $this->assertNotSame('good-token', $user->creatorProfile->fresh()->getRawOriginal('ghn_token'));
        $this->getJson('/api/v1/creator/profile')->assertOk()->assertJsonMissingPath('data.ghn_token');
    }

    // ---- Tải ảnh + AI đọc ----

    public function test_parse_requires_ghn_settings(): void
    {
        $this->parse($this->creator())->assertStatus(400)->assertJsonPath('code', 'GHN_SETTINGS_REQUIRED');
        $this->assertSame([], $this->aiCalls);
    }

    public function test_parse_reads_all_images_in_one_call_and_matches_old_address(): void
    {
        $this->aiResult = $this->aiOrder();
        $user = $this->connectedCreator();

        $response = $this->parse($user, 'old', 3)->assertCreated();

        $this->assertCount(1, $this->aiCalls);
        $this->assertCount(3, $this->aiCalls[0]);
        $this->assertStringStartsWith('image/', $this->aiCalls[0][0]['mime']);
        $response->assertJson(['data' => [
            'status' => 'draft',
            'address_type' => 'old',
            'to_name' => 'Nguyễn Văn A',
            'to_phone' => '0912345678',
            'to_address' => '12 Lê Lợi',
            'to_province_id' => 202,
            'to_district_id' => 1442,
            'to_ward_code' => '20101',
            'to_ward_name' => 'Phường Bến Nghé',
            'item_name' => 'Giày dép',
            'cod_amount' => 350000,
            'weight' => 1000,
            'required_note' => 'CHOXEMHANGKHONGTHU',
            'payment_type_id' => null,
            'note' => null, // shop tự điền
            'low_confidence_fields' => ['cod_amount'],
        ]]);
        $this->assertCount(3, $response->json('data.images'));
    }

    public function test_parse_matches_new_address_without_district(): void
    {
        $this->aiResult = $this->aiOrder(['ward' => 'phường Sài Gòn', 'district' => null, 'province' => 'Thành phố Hồ Chí Minh']);

        $this->parse($this->connectedCreator(), 'new')->assertCreated()->assertJson(['data' => [
            'address_type' => 'new',
            'to_province_id' => 1000001,
            'to_district_id' => null,
            'to_ward_code' => '1003001',
            'to_ward_name' => 'Phường Sài Gòn',
        ]]);
    }

    public function test_unmatched_address_parts_are_left_empty_and_flagged(): void
    {
        $this->aiResult = $this->aiOrder(['district' => 'Quận 9', 'low_confidence_fields' => []]);

        $data = $this->parse($this->connectedCreator())->assertCreated()->json('data');

        $this->assertSame(202, $data['to_province_id']);
        $this->assertNull($data['to_district_id']);
        $this->assertNull($data['to_ward_code']);
        $this->assertEqualsCanonicalizing(['to_district_id', 'to_ward_code'], $data['low_confidence_fields']);
    }

    public function test_address_type_switches_to_what_the_customer_wrote(): void
    {
        $user = $this->connectedCreator();

        $this->aiResult = $this->aiOrder(['ward' => 'P. Sài Gòn', 'district' => null, 'low_confidence_fields' => []]);
        $this->parse($user, 'old')->assertCreated()->assertJson(['data' => [
            'address_type' => 'new',
            'to_province_id' => 1000001,
            'to_ward_code' => '1003001',
            'low_confidence_fields' => ['to_province_id', 'to_ward_code'],
        ]]);

        $this->aiResult = $this->aiOrder(['low_confidence_fields' => []]);
        $this->parse($user, 'new')->assertCreated()->assertJson(['data' => [
            'address_type' => 'old',
            'to_district_id' => 1442,
            'to_ward_code' => '20101',
            'low_confidence_fields' => ['to_province_id', 'to_district_id', 'to_ward_code'],
        ]]);
        $this->assertSame([], $this->resolveCalls);
    }

    public function test_unclear_address_is_looked_up_and_flagged(): void
    {
        $this->aiResult = $this->aiOrder(['ward' => null, 'district' => null, 'province' => null,
            'raw_address' => 'gần chợ Bến Thành', 'low_confidence_fields' => []]);
        $this->resolved = ['address_type' => 'old', 'street' => 'gần chợ', 'province' => ['id' => 202, 'name' => 'Hồ Chí Minh'],
            'district' => ['id' => 1442, 'name' => 'Quận 1'], 'ward' => ['code' => '20102', 'name' => 'Phường Bến Thành']];

        $this->parse($this->connectedCreator())->assertCreated()->assertJson(['data' => [
            'to_province_id' => 202,
            'to_district_id' => 1442,
            'to_ward_code' => '20102',
            'to_address' => 'gần chợ',
            'low_confidence_fields' => ['to_province_id', 'to_district_id', 'to_ward_code'],
        ]]);
        $this->assertSame('gần chợ Bến Thành', $this->resolveCalls[0]['raw_address']);
    }

    public function test_new_ward_wins_over_old_ward_of_the_same_name_when_no_district_is_written(): void
    {
        $user = $this->connectedCreator();
        $this->resolved = ['address_type' => 'old', 'street' => 'thôn Phú La', 'province' => ['id' => 202, 'name' => 'Hồ Chí Minh'],
            'district' => ['id' => 1443, 'name' => 'Huyện Mỹ Đức'], 'ward' => ['code' => '20199', 'name' => 'Xã Sài Gòn']];
        $ai = ['street' => 'thôn Phú La', 'ward' => 'Sài Gòn', 'district' => null, 'low_confidence_fields' => ['address']];

        $this->aiResult = $this->aiOrder([...$ai, 'raw_address' => 'thôn phú la, sài gòn, hcm']);
        $this->parse($user)->assertCreated()->assertJson(['data' => [
            'address_type' => 'new', 'to_province_id' => 1000001, 'to_district_id' => null, 'to_ward_code' => '1003001',
            'to_address' => 'thôn Phú La', 'low_confidence_fields' => ['to_province_id', 'to_ward_code', 'to_address'],
        ]]);

        // Khách có ghi huyện nhưng AI đọc ảnh tách sót: giữ xã cũ
        $this->aiResult = $this->aiOrder([...$ai, 'raw_address' => 'thôn phú la, sài gòn, mỹ đức, hcm']);
        $this->parse($user)->assertCreated()->assertJson(['data' => ['address_type' => 'old', 'to_ward_code' => '20199']]);
    }

    public function test_ward_guessed_from_a_street_or_district_name_is_left_empty(): void
    {
        $user = $this->connectedCreator();
        $old = fn (string $ward) => ['address_type' => 'old', 'street' => 'x', 'province' => ['id' => 202, 'name' => 'Hồ Chí Minh'],
            'district' => ['id' => 1442, 'name' => 'Quận 1'], 'ward' => ['code' => '20102', 'name' => $ward]];
        $new = fn (string $ward) => ['address_type' => 'new', 'street' => 'x', 'province' => ['id' => 1000001, 'name' => 'Hồ Chí Minh'],
            'district' => null, 'ward' => ['code' => '1003001', 'name' => $ward]];

        // [câu khách ghi, kết quả tra, loại / quận / phường còn lại]
        $cases = [
            'tên đường' => ['224/62 Rạch Giá, đường Rạch Giá, hcm', $new('Phường Rạch Giá'), ['old', null, null]],
            'số nhà + tên đường, loại cũ' => ['12 Bến Thành hcm', $old('Phường Bến Thành'), ['old', 1442, null]],
            'tên quận' => ['405/11 bùi đình tuý quận 2 hcm', $new('Phường 2'), ['old', 1443, null]],
            'ghi rõ phường' => ['5 Lê Lợi phường Rạch Giá hcm', $new('Phường Rạch Giá'), ['new', null, '1003001']],
            'tên thành phố cũ + tỉnh mới' => ['68 nguyễn thông, rạch giá, hcm', $new('Phường Rạch Giá'), ['new', null, '1003001']],
            'tìm được trên web' => ['68 nguyễn thông hcm', $new('Phường Rạch Giá'), ['new', null, '1003001']],
        ];
        foreach ($cases as $case => [$raw, $this->resolved, $expected]) {
            $this->aiResult = $this->aiOrder(['street' => 'x', 'ward' => null, 'district' => null, 'raw_address' => $raw]);
            $data = $this->parse($user)->assertCreated()->json('data');
            $this->assertSame($expected, [$data['address_type'], $data['to_district_id'], $data['to_ward_code']], $case);
            if (! $data['to_ward_code']) {
                $this->assertContains('to_ward_code', $data['low_confidence_fields'], $case);
            }
        }
    }

    public function test_stronger_model_is_used_only_when_the_ward_is_still_empty(): void
    {
        $user = $this->connectedCreator();
        $result = fn (?array $district, ?array $ward) => ['address_type' => 'old', 'street' => '50 Nguyễn Trãi',
            'province' => ['id' => 202, 'name' => 'Hồ Chí Minh'], 'district' => $district, 'ward' => $ward];
        $q1 = ['id' => 1442, 'name' => 'Quận 1'];
        $ward = ['code' => '20102', 'name' => 'Phường Bến Thành'];
        $full = $result($q1, $ward);

        // [model thường, model mạnh, có gọi model mạnh không, quận / phường cuối cùng]
        $cases = [
            'đã có phường' => [$full, null, false, [1442, '20102']],
            'trống phường' => [$result($q1, null), $full, true, [1442, '20102']],
            'trống cả quận' => [$result(null, null), $full, true, [1442, '20102']],
            'không ra gì' => [null, $full, true, [1442, '20102']],
            'model mạnh cũng không ra' => [$result($q1, null), null, true, [1442, null]],
            'model mạnh ra ít cấp hơn' => [$result($q1, null), $result(null, null), true, [1442, null]],
        ];
        foreach ($cases as $case => [$this->resolved, $this->strongResolved, $strong, $expected]) {
            $this->resolveStrong = [];
            $this->aiResult = $this->aiOrder(['street' => '50 Nguyễn Trãi', 'ward' => null, 'district' => null, 'raw_address' => '50 nguyễn trãi hcm']);
            $data = $this->parse($user)->assertCreated()->json('data');
            $this->assertSame($strong ? [false, true] : [false], $this->resolveStrong, $case);
            $this->assertSame($expected, [$data['to_district_id'], $data['to_ward_code']], $case);
        }
    }

    public function test_lookup_with_fewer_levels_keeps_the_name_match(): void
    {
        $this->aiResult = $this->aiOrder(['ward' => 'Phường lạ']);
        $this->resolved = ['address_type' => 'old', 'street' => null, 'province' => ['id' => 201, 'name' => 'Hà Nội'], 'district' => null, 'ward' => null];

        $this->parse($this->connectedCreator())->assertCreated()->assertJson(['data' => [
            'to_province_id' => 202, 'to_district_id' => 1442, 'to_ward_code' => null,
        ]]);
    }

    public function test_parse_still_creates_empty_draft_when_ai_fails(): void
    {
        $this->aiResult = null;

        $this->parse($this->connectedCreator())->assertCreated()->assertJson(['data' => [
            'status' => 'draft',
            'to_name' => null,
            'to_phone' => null,
            'to_province_id' => null,
            'cod_amount' => 0,
            'item_name' => 'Giày dép',
            'low_confidence_fields' => [],
        ]]);
    }

    public function test_parse_validates_images(): void
    {
        $user = $this->connectedCreator();
        $this->parse($user, 'old', 11)->assertStatus(422)->assertJsonValidationErrors('images');
        $this->actingAs($user)->postJson('/api/v1/creator/shipping-orders/parse', ['address_type' => 'old'])
            ->assertStatus(422)->assertJsonValidationErrors('images');
    }

    public function test_parse_returns_immediately_and_ai_reads_in_background(): void
    {
        Queue::fake();
        $this->aiResult = $this->aiOrder();

        $id = $this->parse($this->connectedCreator())->assertCreated()
            ->assertJsonPath('data.status', 'reading')
            ->assertJsonPath('data.to_name', null)
            ->assertJsonCount(2, 'data.images')
            ->json('data.id');
        $this->assertSame([], $this->aiCalls);
        Queue::assertPushed(ReadShippingOrderImages::class, fn ($job) => $job->orderId === $id);

        // Đang đọc ảnh: chưa sửa / gửi được
        $this->putJson("/api/v1/creator/shipping-orders/{$id}", ['to_name' => 'B'])->assertStatus(409)->assertJsonPath('code', 'INVALID_STATE');
        $this->postJson("/api/v1/creator/shipping-orders/{$id}/submit", ['payment_type_id' => 2])->assertStatus(409);

        (new ReadShippingOrderImages($id))->handle(app(ShippingOrderService::class), app(AddressJobService::class));

        $this->getJson("/api/v1/creator/shipping-orders/{$id}")->assertOk()->assertJson(['data' => [
            'status' => 'draft',
            'to_name' => 'Nguyễn Văn A',
            'to_ward_code' => '20101',
        ]]);
        $this->assertCount(2, $this->aiCalls[0]);
    }

    public function test_reading_order_can_be_deleted_and_failed_job_leaves_empty_draft(): void
    {
        Queue::fake();
        $user = $this->connectedCreator();

        $deleted = $this->parse($user)->json('data.id');
        $this->deleteJson("/api/v1/creator/shipping-orders/{$deleted}")->assertNoContent();
        (new ReadShippingOrderImages($deleted))->handle(app(ShippingOrderService::class), app(AddressJobService::class));
        $this->assertSame([], $this->aiCalls);

        $id = $this->parse($user)->json('data.id');
        (new ReadShippingOrderImages($id))->failed(new \RuntimeException('timeout'));
        $this->getJson("/api/v1/creator/shipping-orders/{$id}")->assertJsonPath('data.status', 'draft');
    }

    // ---- Sửa đơn ----

    public function test_update_resolves_location_names_and_clears_lower_levels(): void
    {
        $this->aiResult = $this->aiOrder();
        $user = $this->connectedCreator();
        $id = $this->parse($user)->json('data.id');

        // Đổi quận -> phường cũ bị xoá để chọn lại; sửa tiền -> bỏ tô vàng
        $this->putJson("/api/v1/creator/shipping-orders/{$id}", ['to_district_id' => 1443, 'cod_amount' => 400000])
            ->assertOk()->assertJson(['data' => [
                'to_district_id' => 1443,
                'to_district_name' => 'Quận 2',
                'to_ward_code' => null,
                'cod_amount' => 400000,
                'low_confidence_fields' => [],
            ]]);

        $this->putJson("/api/v1/creator/shipping-orders/{$id}", ['to_ward_code' => '20102'])
            ->assertOk()->assertJsonPath('data.to_ward_name', 'Phường Bến Thành');

        $this->putJson("/api/v1/creator/shipping-orders/{$id}", ['to_ward_code' => '99999'])
            ->assertStatus(422)->assertJsonValidationErrors('to_ward_code');

        // Đổi sang địa chỉ mới: xoá tỉnh / quận / phường cũ
        $this->putJson("/api/v1/creator/shipping-orders/{$id}", ['address_type' => 'new'])
            ->assertOk()->assertJson(['data' => ['address_type' => 'new', 'to_province_id' => null, 'to_ward_code' => null]]);
    }

    public function test_other_users_orders_are_not_found(): void
    {
        $this->aiResult = $this->aiOrder();
        $id = $this->parse($this->connectedCreator())->json('data.id');

        $other = $this->connectedCreator();
        $this->actingAs($other)->getJson("/api/v1/creator/shipping-orders/{$id}")->assertNotFound();
        $this->getJson('/api/v1/creator/shipping-orders')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_list_can_be_searched_by_phone(): void
    {
        $user = $this->connectedCreator();
        $first = $this->submittedOrder($user, 'A', extra: ['to_phone' => '0946913696']);
        $second = $this->submittedOrder($user, 'B', extra: ['to_phone' => '0369612345']);
        $this->submittedOrder($this->connectedCreator(), 'C', extra: ['to_phone' => '0946913696']);
        $this->actingAs($user);

        $cases = [
            '696' => [$first->id], '3696' => [$first->id], '2345' => [$second->id], // số cuối
            '0946913696' => [$first->id], '+84 946 913 696' => [$first->id], '6913696' => [$first->id],
            '0946' => [], '094691369' => [], '999' => [], // chưa đủ số thì chỉ so số cuối
            '' => [$second->id, $first->id],
        ];
        foreach ($cases as $phone => $ids) {
            $found = $this->getJson('/api/v1/creator/shipping-orders?'.http_build_query(['phone' => (string) $phone]))->assertOk()->json('data.*.id');
            $this->assertSame($ids, $found, "phone={$phone}");
        }
        $this->getJson('/api/v1/creator/shipping-orders?phone=696&status=draft')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_list_filters_and_counts_by_ghn_group(): void
    {
        $user = $this->connectedCreator();
        $picking = $this->submittedOrder($user, 'A', extra: ['ghn_status' => 'picking', 'to_phone' => '0900000001']);
        $collect = $this->submittedOrder($user, 'B', extra: ['ghn_status' => 'money_collect_picking', 'to_phone' => '0900000002']);
        $delivered = $this->submittedOrder($user, 'C', extra: ['ghn_status' => 'delivered', 'to_phone' => '0900000001']);
        $noCode = $this->submittedOrder($user, 'D');
        $odd = $this->submittedOrder($user, 'E', extra: ['ghn_status' => 'ma_moi']);
        $draft = $this->submittedOrder($user, 'F', extra: ['status' => 'draft', 'ghn_order_code' => null]);
        $this->submittedOrder($this->connectedCreator(), 'G', extra: ['ghn_status' => 'picking']);
        $this->actingAs($user);
        $api = '/api/v1/creator/shipping-orders';

        $this->getJson($api)->assertOk()->assertJsonCount(6, 'data')
            ->assertJsonPath('counts', ['all' => 6, 'draft' => 1, 'picking' => 2, 'submitted' => 1, 'delivered' => 1, 'other' => 1]);
        $cases = ['picking' => [$collect->id, $picking->id], 'delivered' => [$delivered->id], 'submitted' => [$noCode->id],
            'other' => [$odd->id], 'draft' => [$draft->id], 'cancel' => []];
        foreach ($cases as $group => $ids) {
            $this->assertSame($ids, $this->getJson("{$api}?group={$group}")->assertOk()->json('data.*.id'), "group={$group}");
        }
        // Đếm theo ô tìm SĐT, không theo nhóm đang chọn
        $this->getJson("{$api}?group=delivered&phone=0001")->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('counts', ['all' => 2, 'picking' => 1, 'delivered' => 1]);
        $this->getJson("{$api}?group=khong_co")->assertUnprocessable();
    }

    // ---- Gửi GHN ----

    public function test_submit_creates_ghn_order_with_names_and_locks_the_order(): void
    {
        $this->aiResult = $this->aiOrder();
        $user = $this->connectedCreator();
        $id = $this->parse($user)->json('data.id');

        $this->postJson("/api/v1/creator/shipping-orders/{$id}/submit", [])
            ->assertStatus(422)->assertJsonValidationErrors('payment_type_id');

        $this->postJson("/api/v1/creator/shipping-orders/{$id}/submit", ['payment_type_id' => 2])
            ->assertOk()->assertJson(['data' => [
                'status' => 'submitted',
                'payment_type_id' => 2,
                'ghn_order_code' => 'GHN123',
                'ghn_status' => 'ready_to_pick',
                'shipping_fee' => 33000,
            ]]);

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), 'shipping-order/create')
            && $r->header('ShopId')[0] === '885'
            && $r['client_order_code'] === "A51-{$id}"
            && $r['is_new_to_address'] === false
            && $r['to_province_name'] === 'Hồ Chí Minh'
            && $r['to_district_name'] === 'Quận 1'
            && $r['to_ward_name'] === 'Phường Bến Nghé'
            && $r['required_note'] === 'CHOXEMHANGKHONGTHU'
            && $r['cod_amount'] === 350000
            && $r['cod_failed_amount'] === 25000
            && $r['weight'] === 1000
            && $r['content'] === 'Giày dép');

        $this->postJson("/api/v1/creator/shipping-orders/{$id}/submit", ['payment_type_id' => 2])
            ->assertStatus(409)->assertJsonPath('code', 'INVALID_STATE');
        $this->putJson("/api/v1/creator/shipping-orders/{$id}", ['to_name' => 'B'])->assertStatus(409);
        $this->deleteJson("/api/v1/creator/shipping-orders/{$id}")->assertStatus(409);
    }

    public function test_submit_rejects_incomplete_order_without_calling_ghn(): void
    {
        $this->aiResult = null;
        $id = $this->parse($this->connectedCreator())->json('data.id');

        $this->postJson("/api/v1/creator/shipping-orders/{$id}/submit", ['payment_type_id' => 1])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['to_name', 'to_phone', 'to_address', 'to_province_id', 'to_district_id', 'to_ward_code']);

        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), 'shipping-order/create'));
    }

    public function test_ghn_rejection_marks_order_failed_and_can_be_fixed_and_resent(): void
    {
        $this->aiResult = $this->aiOrder(['to_phone' => '0999999999']);
        $id = $this->parse($this->connectedCreator())->json('data.id');

        $this->postJson("/api/v1/creator/shipping-orders/{$id}/submit", ['payment_type_id' => 1])
            ->assertStatus(422)->assertJson(['code' => 'GHN_ERROR', 'message' => 'Số điện thoại không hợp lệ']);
        $this->getJson("/api/v1/creator/shipping-orders/{$id}")
            ->assertJson(['data' => ['status' => 'failed', 'error_message' => 'Số điện thoại không hợp lệ']]);

        $this->putJson("/api/v1/creator/shipping-orders/{$id}", ['to_phone' => '0912345678'])->assertOk();
        $this->postJson("/api/v1/creator/shipping-orders/{$id}/submit", ['payment_type_id' => 1])
            ->assertOk()->assertJson(['data' => ['status' => 'submitted', 'error_message' => null]]);
    }

    public function test_delete_draft_removes_images(): void
    {
        $this->aiResult = $this->aiOrder();
        $id = $this->parse($this->connectedCreator(), 'old', 1)->json('data.id');
        $path = ShippingOrder::query()->findOrFail($id)->images()->value('path');

        $this->deleteJson("/api/v1/creator/shipping-orders/{$id}")->assertNoContent();

        $this->assertDatabaseMissing('shipping_orders', ['id' => $id]);
        $this->assertFalse(\Storage::disk('media')->exists($path));
    }

    // ---- Cập nhật trạng thái từ GHN ----

    private function submittedOrder(User $user, string $ghnCode, int $daysAgo = 1, array $extra = []): ShippingOrder
    {
        return ShippingOrder::query()->create([
            'user_id' => $user->id,
            'status' => 'submitted',
            'address_type' => 'old',
            'item_name' => 'Hàng',
            'weight' => 1000,
            'required_note' => 'CHOXEMHANGKHONGTHU',
            'ghn_order_code' => $ghnCode,
            'submitted_at' => now()->subDays($daysAgo),
            ...$extra,
        ]);
    }

    public function test_sync_statuses_only_touches_own_unfinished_orders_of_any_age(): void
    {
        $user = $this->connectedCreator();
        $recent = $this->submittedOrder($user, 'RECENT');
        $unchanged = $this->submittedOrder($user, 'SAME', extra: ['ghn_status' => 'delivering', 'shipping_fee' => 41000]);
        $old = $this->submittedOrder($user, 'OLD', daysAgo: 90, extra: ['ghn_status' => 'returning']);
        $finished = [];
        foreach (['delivered', 'returned', 'cancel'] as $status) {
            $finished[$status] = $this->submittedOrder($user, 'DONE-'.$status, extra: ['ghn_status' => $status]);
        }
        $draft = $this->submittedOrder($user, 'DRAFT', extra: ['status' => 'draft']);
        $others = $this->submittedOrder($this->connectedCreator(), 'OTHER');

        $this->actingAs($user)->postJson('/api/v1/creator/shipping-orders/sync-statuses')
            ->assertStatus(202)->assertExactJson(['data' => ['running' => false, 'total' => 3, 'done' => 3, 'updated' => 2, 'failed' => 0, 'error' => null]]);

        $this->assertSame('delivering', $recent->fresh()->ghn_status);
        $this->assertSame('delivering', $unchanged->fresh()->ghn_status);
        $this->assertSame('delivering', $old->fresh()->ghn_status, 'Đơn cũ chưa xong vẫn được cập nhật');
        foreach ($finished as $status => $order) {
            $this->assertSame($status, $order->fresh()->ghn_status);
        }
        foreach ([$draft, $others] as $skipped) {
            $this->assertNull($skipped->fresh()->ghn_status);
        }
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'order_code=DONE')
            || str_contains($r->url(), 'order_code=DRAFT') || str_contains($r->url(), 'order_code=OTHER'));

        $this->getJson("/api/v1/creator/shipping-orders/{$recent->id}")->assertJsonPath('data.ghn_status', 'delivering');
    }

    public function test_sync_statuses_keeps_going_when_one_order_fails(): void
    {
        $user = $this->connectedCreator();
        $good = $this->submittedOrder($user, 'GOOD');
        $bad = $this->submittedOrder($user, 'BAD', extra: ['ghn_status' => 'picking']);

        $this->actingAs($user)->postJson('/api/v1/creator/shipping-orders/sync-statuses')
            ->assertStatus(202)->assertExactJson(['data' => ['running' => false, 'total' => 2, 'done' => 2, 'updated' => 1, 'failed' => 1, 'error' => null]]);

        $this->assertSame('delivering', $good->fresh()->ghn_status);
        $this->assertSame('picking', $bad->fresh()->ghn_status);
    }

    public function test_sync_statuses_reports_ghn_error_when_every_order_fails(): void
    {
        $user = $this->connectedCreator();
        $this->submittedOrder($user, 'BAD');

        $this->actingAs($user)->postJson('/api/v1/creator/shipping-orders/sync-statuses')
            ->assertStatus(202)->assertJson(['data' => ['running' => false, 'failed' => 1, 'error' => 'Không tìm thấy đơn']]);
    }

    public function test_sync_statuses_queues_one_order_at_a_time(): void
    {
        Queue::fake();
        $user = $this->connectedCreator();
        $ids = array_map(fn ($code) => $this->submittedOrder($user, $code)->id, ['A', 'B', 'C']);
        $url = '/api/v1/creator/shipping-orders/sync-statuses';
        $progress = fn (array $p) => $this->getJson($url)->assertOk()->assertJson(['data' => $p]);
        $last = fn () => Queue::pushed(SyncShippingOrder::class)->last();
        $run = fn () => $last()->handle(app(ShippingOrderService::class));

        // Bấm 2 lần: chỉ 1 lượt, chưa gọi GHN trong request
        $this->actingAs($user);
        $this->getJson($url)->assertOk()->assertExactJson(['data' => null]);
        $this->postJson($url)->assertStatus(202)->assertJson(['data' => ['running' => true, 'total' => 3, 'done' => 0]]);
        $this->postJson($url)->assertStatus(202)->assertJson(['data' => ['running' => true, 'total' => 3]]);
        Queue::assertPushed(SyncShippingOrder::class, 1);
        $this->assertSame($ids, $last()->orderIds);
        Http::assertNothingSent();

        // Đơn khác đang được cập nhật: chờ, không làm cùng lúc
        $lock = Cache::lock(SyncShippingOrder::LOCK, 60);
        $lock->get();
        $run();
        Http::assertNothingSent();
        $this->assertSame($ids, $last()->orderIds);
        $this->assertNotNull($last()->delay);
        $lock->release();

        // Mỗi job đúng 1 đơn rồi xếp các đơn còn lại
        $run();
        $this->assertSame(1, ShippingOrder::query()->where('ghn_status', 'delivering')->count());
        $this->assertSame(array_slice($ids, 1), $last()->orderIds);
        $progress(['running' => true, 'done' => 1, 'updated' => 1]);

        // Job hỏng bất ngờ: bỏ qua đơn đó, vẫn làm tiếp đơn sau
        $last()->failed(null);
        $this->assertSame([$ids[2]], $last()->orderIds);
        $run();
        $progress(['running' => false, 'total' => 3, 'done' => 3, 'updated' => 2, 'failed' => 1, 'error' => null]);
        Queue::assertPushed(SyncShippingOrder::class, 4);
    }

    public function test_auto_sync_runs_two_hours_after_the_last_sync_of_each_shop(): void
    {
        $user = $this->connectedCreator();
        $order = $this->submittedOrder($user, 'A');
        $broken = $this->connectedCreator();
        $this->submittedOrder($broken, 'BAD');
        $this->submittedOrder($this->creator(), 'NOGHN'); // chưa kết nối GHN: bỏ qua
        $details = fn (string $code) => Http::recorded(fn (Request $r) => str_contains($r->url(), "detail?order_code={$code}"))->count();

        // Bấm tay: 2 giờ sau mới tự cập nhật; shop lỗi không chặn shop khác và cũng chờ 2 giờ
        $this->actingAs($user)->postJson('/api/v1/creator/shipping-orders/sync-statuses')->assertStatus(202);
        $this->ghnStatus = 'delivered';
        $this->artisan('shipping:sync-statuses')->assertSuccessful();
        $this->travel(115)->minutes();
        $this->artisan('shipping:sync-statuses')->assertSuccessful();
        $this->assertSame('delivering', $order->fresh()->ghn_status);
        $this->assertSame([1, 1], [$details('A'), $details('BAD')]);

        $this->travel(6)->minutes();
        $this->artisan('shipping:sync-statuses')->assertSuccessful();
        $this->assertSame('delivered', $order->fresh()->ghn_status);
        $this->assertSame([2, 2, 0], [$details('A'), $details('BAD'), $details('NOGHN')]);

        // Đã giao: không hỏi GHN nữa
        $this->travel(3)->hours();
        $this->artisan('shipping:sync-statuses')->assertSuccessful();
        $this->assertSame(2, $details('A'));
    }

    public function test_sync_statuses_requires_ghn_settings(): void
    {
        $this->actingAs($this->creator())->postJson('/api/v1/creator/shipping-orders/sync-statuses')
            ->assertStatus(400)->assertJsonPath('code', 'GHN_SETTINGS_REQUIRED');
    }

    // ---- Sửa / huỷ đơn đã gửi GHN ----

    private function waitingOrder(User $user, string $ghnCode = 'WAIT'): ShippingOrder
    {
        $this->ghnStatus = 'ready_to_pick';

        return $this->submittedOrder($user, $ghnCode, extra: [
            'to_name' => 'A', 'to_phone' => '0912345678', 'to_address' => '12 Lê Lợi',
            'to_province_id' => 202, 'to_province_name' => 'Hồ Chí Minh',
            'to_district_id' => 1442, 'to_district_name' => 'Quận 1',
            'to_ward_code' => '20101', 'to_ward_name' => 'Phường Bến Nghé',
            'cod_amount' => 350000, 'note' => 'Gọi trước', 'payment_type_id' => 2, 'shipping_fee' => 33000,
        ]);
    }

    /** @return array<int, array> nội dung các request đã gửi tới đường dẫn GHN này */
    private function ghnBodies(string $path): array
    {
        return Http::recorded(fn (Request $r) => str_ends_with($r->url(), $path))->map(fn ($pair) => $pair[0]->data())->values()->all();
    }

    public function test_failed_delivery_amount_follows_who_pays_shipping(): void
    {
        $this->aiResult = $this->aiOrder();
        $user = $this->connectedCreator();
        $id = $this->parse($user)->json('data.id');
        $this->postJson("/api/v1/creator/shipping-orders/{$id}/submit", ['payment_type_id' => 1])->assertOk();
        $this->assertSame(0, $this->ghnBodies('shipping-order/create')[0]['cod_failed_amount']);

        // Đơn đã gửi: đổi người trả ship thì đổi theo
        $order = $this->waitingOrder($user);
        foreach ([1 => 0, 2 => 25000] as $payer => $amount) {
            $this->putJson("/api/v1/creator/shipping-orders/{$order->id}/ghn", ['payment_type_id' => $payer])->assertOk();
            $this->assertEquals(
                ['order_code' => 'WAIT', 'payment_type_id' => $payer, 'cod_failed_amount' => $amount],
                collect($this->ghnBodies('shipping-order/update'))->last(),
            );
        }
    }

    public function test_insurance_value_follows_cod_until_edited(): void
    {
        $this->aiResult = $this->aiOrder();
        $user = $this->connectedCreator();
        $sent = function (array $changes) use ($user): int {
            $id = $this->parse($user)->json('data.id');
            $url = "/api/v1/creator/shipping-orders/{$id}";
            $this->getJson($url)->assertJsonPath('data.insurance_value', null);
            $this->putJson($url, $changes)->assertOk();
            $value = $this->postJson("{$url}/submit", ['payment_type_id' => 1])->assertOk()->json('data.insurance_value');
            $this->assertSame($value, collect($this->ghnBodies('shipping-order/create'))->last()['insurance_value']);

            return $value;
        };

        $this->assertSame(400000, $sent(['cod_amount' => 400000]));
        $this->assertSame(5000000, $sent(['cod_amount' => 6000000]));
        $this->assertSame(700000, $sent(['cod_amount' => 0, 'insurance_value' => 700000]));
        $this->assertSame(0, $sent(['insurance_value' => 0]));

        $id = $this->parse($user)->json('data.id');
        $this->putJson("/api/v1/creator/shipping-orders/{$id}", ['insurance_value' => 5000001])
            ->assertStatus(422)->assertJsonValidationErrors('insurance_value');
    }

    public function test_edit_insurance_value_of_submitted_order(): void
    {
        $user = $this->connectedCreator();
        $order = $this->waitingOrder($user);
        $url = "/api/v1/creator/shipping-orders/{$order->id}";

        // Đơn gửi trước khi có trường này: chưa khai, đổi tiền thu hộ không tự khai thêm
        $this->actingAs($user)->getJson($url)->assertJsonPath('data.insurance_value', 0);
        $this->putJson("{$url}/ghn", ['cod_amount' => 400000])->assertOk()->assertJsonPath('data.insurance_value', 0);
        $this->assertSame([], $this->ghnBodies('shipping-order/update'));

        $this->putJson("{$url}/ghn", ['insurance_value' => 500000])->assertOk()->assertJsonPath('data.insurance_value', 500000);
        $this->assertSame([['order_code' => 'WAIT', 'insurance_value' => 500000]], $this->ghnBodies('shipping-order/update'));
    }

    public function test_edit_submitted_order_sends_only_changes_to_ghn(): void
    {
        $user = $this->connectedCreator();
        $order = $this->waitingOrder($user);

        $this->actingAs($user)->putJson("/api/v1/creator/shipping-orders/{$order->id}/ghn", ['to_name' => 'B', 'note' => null, 'cod_amount' => 400000])
            ->assertOk()->assertJson(['data' => [
                'status' => 'submitted', 'ghn_status' => 'ready_to_pick', 'to_name' => 'B', 'note' => null,
                'cod_amount' => 400000, 'shipping_fee' => 41000,
            ]]);

        $this->assertSame([['order_code' => 'WAIT', 'to_name' => 'B', 'note' => '']], $this->ghnBodies('shipping-order/update'));
        $this->assertSame([['order_code' => 'WAIT', 'cod_amount' => 400000]], $this->ghnBodies('shipping-order/updateCOD'));
    }

    public function test_edit_submitted_order_address_sends_the_whole_address(): void
    {
        $user = $this->connectedCreator();
        $order = $this->waitingOrder($user);
        $url = "/api/v1/creator/shipping-orders/{$order->id}/ghn";

        $this->actingAs($user)->putJson($url, ['to_ward_code' => '20102'])->assertOk();
        $this->putJson($url, ['address_type' => 'new', 'to_province_id' => 1000001, 'to_ward_code' => '1003001'])->assertOk();

        [$ward, $new] = $this->ghnBodies('shipping-order/update');
        $this->assertEquals([
            'order_code' => 'WAIT', 'to_address' => '12 Lê Lợi, Phường Bến Thành, Quận 1, Hồ Chí Minh', 'is_new_to_address' => false,
            'to_province_name' => 'Hồ Chí Minh', 'to_district_name' => 'Quận 1', 'to_ward_name' => 'Phường Bến Thành',
            'to_district_id' => 1442, 'to_ward_code' => '20102',
        ], $ward);
        $this->assertEquals([
            'order_code' => 'WAIT', 'to_address' => '12 Lê Lợi, Phường Sài Gòn, Hồ Chí Minh', 'is_new_to_address' => true,
            'to_province_name' => 'Hồ Chí Minh', 'to_district_name' => '', 'to_ward_name' => 'Phường Sài Gòn',
        ], $new);
        $this->assertSame([], $this->ghnBodies('shipping-order/updateCOD'));
    }

    public function test_edit_submitted_order_rejected_by_ghn_changes_nothing(): void
    {
        $user = $this->connectedCreator();
        $order = $this->waitingOrder($user);
        $url = "/api/v1/creator/shipping-orders/{$order->id}/ghn";

        $this->actingAs($user)->putJson($url, ['to_phone' => '0999999999', 'cod_amount' => 1])
            ->assertStatus(422)->assertJson(['code' => 'GHN_ERROR', 'message' => 'Số điện thoại không hợp lệ']);
        $this->putJson($url, ['to_name' => null])->assertStatus(422)->assertJsonValidationErrors('to_name');
        $this->putJson($url, ['payment_type_id' => null])->assertStatus(422)->assertJsonValidationErrors('payment_type_id');

        $fresh = $order->fresh();
        $this->assertSame(['A', '0912345678', 350000, 'submitted'], [$fresh->to_name, $fresh->to_phone, $fresh->cod_amount, $fresh->status->value]);
        $this->assertSame([], $this->ghnBodies('shipping-order/updateCOD'));
    }

    public function test_edit_submitted_order_keeps_old_cod_when_ghn_rejects_only_cod(): void
    {
        $user = $this->connectedCreator();
        $order = $this->waitingOrder($user);
        $this->codRejected = true;

        $this->actingAs($user)->putJson("/api/v1/creator/shipping-orders/{$order->id}/ghn", ['to_name' => 'B', 'cod_amount' => 1])
            ->assertStatus(422)->assertJson(['code' => 'GHN_COD_NOT_UPDATED',
                'message' => 'Đã cập nhật các thông tin khác, riêng tiền thu hộ chưa đổi được: Đơn hàng không cho phép đổi COD']);

        $this->assertSame(['B', 350000], [$order->fresh()->to_name, $order->fresh()->cod_amount]);
    }

    public function test_cancel_submitted_order(): void
    {
        $user = $this->connectedCreator();
        $order = $this->waitingOrder($user);
        $url = "/api/v1/creator/shipping-orders/{$order->id}/cancel";

        $this->actingAs($user)->postJson($url)->assertStatus(422)->assertJsonValidationErrors('reason_code');
        $this->postJson($url, ['reason_code' => 'GHN-CO003'])
            ->assertOk()->assertJson(['data' => ['status' => 'submitted', 'ghn_status' => 'cancel']]);
        $this->assertSame([['order_codes' => ['WAIT'], 'reason_code' => 'GHN-CO003']], $this->ghnBodies('switch-status/cancel'));

        // Đã huỷ sẵn bên GHN: không gọi huỷ lần nữa
        $this->ghnStatus = 'cancel';
        $this->postJson($url, ['reason_code' => 'GHN-CO003'])->assertOk();
        $this->assertCount(1, $this->ghnBodies('switch-status/cancel'));
    }

    public function test_cancel_refused_by_ghn_keeps_the_order(): void
    {
        $user = $this->connectedCreator();
        $order = $this->waitingOrder($user, 'LATE');

        $this->actingAs($user)->postJson("/api/v1/creator/shipping-orders/{$order->id}/cancel", ['reason_code' => 'GHN-CO001'])
            ->assertStatus(422)->assertJson(['code' => 'GHN_ERROR', 'message' => 'Không được phép cập nhật picked => cancel']);
        $this->assertSame('ready_to_pick', $order->fresh()->ghn_status);
    }

    public function test_edit_keeps_the_old_fee_while_ghn_has_no_fee(): void
    {
        Sleep::fake();
        $user = $this->connectedCreator();
        $order = $this->waitingOrder($user);
        $url = "/api/v1/creator/shipping-orders/{$order->id}/ghn";

        $this->ghnFees = [0, 0];
        $this->actingAs($user)->putJson($url, ['to_name' => 'B'])->assertOk()->assertJsonPath('data.shipping_fee', 33000);
        $this->ghnFees = [0, 45000];
        $this->putJson($url, ['to_name' => 'C'])->assertOk()->assertJsonPath('data.shipping_fee', 45000);
    }

    public function test_sync_statuses_also_updates_fee_and_cod(): void
    {
        $user = $this->connectedCreator();
        $order = $this->submittedOrder($user, 'A', extra: ['ghn_status' => 'delivering', 'shipping_fee' => 33000, 'cod_amount' => 350000]);
        $url = '/api/v1/creator/shipping-orders/sync-statuses';
        $this->actingAs($user);

        // GHN không trả phí và tiền thu hộ: giữ số cũ
        $this->ghnFees = [0];
        $this->postJson($url)->assertStatus(202)->assertExactJson(['data' => ['running' => false, 'total' => 1, 'done' => 1, 'updated' => 0, 'failed' => 0, 'error' => null]]);
        $this->assertSame([33000, 350000], [$order->fresh()->shipping_fee, $order->fresh()->cod_amount]);

        // Trạng thái không đổi nhưng phí, tiền thu hộ đổi (kể cả bỏ thu hộ)
        $this->ghnCod = 0;
        $this->postJson($url)->assertStatus(202)->assertExactJson(['data' => ['running' => false, 'total' => 1, 'done' => 1, 'updated' => 1, 'failed' => 0, 'error' => null]]);
        $this->assertSame([41000, 0], [$order->fresh()->shipping_fee, $order->fresh()->cod_amount]);
    }

    public function test_submitted_order_can_be_edited_and_cancelled_while_picking(): void
    {
        $user = $this->connectedCreator();

        $this->actingAs($user);
        foreach (['picking', 'money_collect_picking'] as $i => $status) {
            $order = $this->waitingOrder($user, "PICK{$i}");
            $this->ghnStatus = $status;
            $this->putJson("/api/v1/creator/shipping-orders/{$order->id}/ghn", ['to_name' => "B{$i}"])
                ->assertOk()->assertJson(['data' => ['to_name' => "B{$i}", 'ghn_status' => $status]]);
            $this->postJson("/api/v1/creator/shipping-orders/{$order->id}/cancel", ['reason_code' => 'GHN-CO001'])
                ->assertOk()->assertJsonPath('data.ghn_status', 'cancel');
        }
        $this->assertCount(2, $this->ghnBodies('switch-status/cancel'));
    }

    public function test_edit_and_cancel_are_refused_after_pickup(): void
    {
        $user = $this->connectedCreator();
        $order = $this->waitingOrder($user);
        $draft = $this->submittedOrder($user, 'DRAFT', extra: ['status' => 'draft']);
        // a51 còn ghi chờ lấy hàng nhưng GHN đã tới lấy
        $this->ghnStatus = 'picked';

        $this->actingAs($user);
        foreach ([$order, $draft] as $o) {
            $this->putJson("/api/v1/creator/shipping-orders/{$o->id}/ghn", ['to_name' => 'B'])->assertStatus(409)->assertJsonPath('code', 'INVALID_STATE');
            $this->postJson("/api/v1/creator/shipping-orders/{$o->id}/cancel", ['reason_code' => 'GHN-CO001'])->assertStatus(409);
        }
        $this->assertSame('picked', $order->fresh()->ghn_status);
        $this->assertSame([], $this->ghnBodies('shipping-order/update'));
        $this->assertSame([], $this->ghnBodies('switch-status/cancel'));

        $this->actingAs($this->connectedCreator())
            ->postJson("/api/v1/creator/shipping-orders/{$order->id}/cancel", ['reason_code' => 'GHN-CO001'])->assertNotFound();
    }

    // ---- Danh mục ----

    public function test_catalog_endpoints(): void
    {
        $this->actingAs($this->connectedCreator());

        $this->getJson('/api/v1/shipping/ghn/provinces?address_type=old')
            ->assertOk()->assertJsonPath('data.0', ['id' => 202, 'name' => 'Hồ Chí Minh']);
        $this->getJson('/api/v1/shipping/ghn/districts?province_id=202')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/shipping/ghn/wards?district_id=1442')
            ->assertOk()->assertJsonPath('data.0', ['code' => '20101', 'name' => 'Phường Bến Nghé']);
        $this->getJson('/api/v1/shipping/ghn/wards?province_id=1000001&address_type=new')
            ->assertOk()->assertJsonPath('data.0.code', '1003001');
    }

    public function test_normalize_address_names(): void
    {
        $this->assertSame('ho chi minh', GhnCatalog::normalize('Thành phố Hồ Chí Minh'));
        $this->assertSame('ho chi minh', GhnCatalog::normalize('TP. HCM'));
        $this->assertSame('1', GhnCatalog::normalize('Quận 1'));
        $this->assertSame('1', GhnCatalog::normalize('Q1'));
        $this->assertSame('5', GhnCatalog::normalize('Phường 05'));
        $this->assertSame('phu nhuan', GhnCatalog::normalize('Phú Nhuận'));
        $this->assertSame('ben nghe', GhnCatalog::normalize('P. Bến Nghé'));
        $this->assertSame('dong da', GhnCatalog::normalize('Đống Đa'));
    }
}
