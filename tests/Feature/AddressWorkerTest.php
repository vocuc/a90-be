<?php

namespace Tests\Feature;

use App\Jobs\ReadShippingOrderImages;
use App\Models\AddressJob;
use App\Models\ShippingOrder;
use App\Models\User;
use App\Models\Worker;
use App\Services\Shipping\AddressJobService;
use App\Services\Shipping\ShippingOrderReader;
use App\Services\Shipping\ShippingOrderService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Worker điều phối đọc ảnh đơn GHN (việc address, skill /doc-don-ghn); worker không làm thì gọi Claude API. */
class AddressWorkerTest extends TestCase
{
    private const GHN = 'https://online-gateway.ghn.vn/shiip/public-api/';

    private User $shop;

    private int $apiReads = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->freezeSecond();
        $this->shop = $this->creator();
        $this->shop->creatorProfile->update(['ghn_token' => 'good-token', 'ghn_shop_id' => 885]);
        $this->shop = $this->shop->fresh();

        $this->app->instance(ShippingOrderReader::class, new class(fn () => $this->apiReads++) implements ShippingOrderReader
        {
            public function __construct(private \Closure $onRead) {}

            public function read(array $images): ?array
            {
                ($this->onRead)();

                return null;
            }
        });
        Http::fake([
            self::GHN.'master-data/province' => Http::response(['code' => 200, 'data' => [['ProvinceID' => 202, 'ProvinceName' => 'Hồ Chí Minh']]]),
            self::GHN.'master-data/district*' => Http::response(['code' => 200, 'data' => [['DistrictID' => 1442, 'DistrictName' => 'Quận 1']]]),
            self::GHN.'master-data/ward*' => Http::response(['code' => 200, 'data' => [
                ['WardCode' => '20101', 'WardName' => 'Phường Bến Nghé'], ['WardCode' => '20102', 'WardName' => 'Phường Bến Thành'],
            ]]),
            self::GHN.'v3/master-data/province/all*' => Http::response(['code' => 200, 'data' => [['_id' => 1000001, 'name' => 'Hồ Chí Minh']]]),
            self::GHN.'v3/master-data/ward/all-by-province-id*' => Http::response(['code' => 200, 'data' => [['_id' => 1003001, 'name' => 'Phường Sài Gòn']]]),
        ]);
    }

    private function dispatcher(bool $online = true): array
    {
        [$worker, $token] = Worker::register('may-'.Str::random(4), Worker::TYPE_DISPATCH);
        $worker->users()->attach($this->shop->id);
        $worker->forceFill(['last_seen_at' => $online ? now() : now()->subMinutes(10)])->save();

        return [$worker, $token];
    }

    private function parse(): int
    {
        return $this->actingAs($this->shop)->post('/api/v1/creator/shipping-orders/parse', [
            'address_type' => 'old', 'images' => [UploadedFile::fake()->image('chat.png', 400, 800)],
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');
    }

    private function worker(string $token, string $method, string $uri, array $body = [])
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token)->json($method, "/api/v1/worker-jobs{$uri}", $body);
    }

    /** Chạy job dự phòng của đơn. */
    private function fallback(int $orderId): void
    {
        (new ReadShippingOrderImages($orderId, AddressJob::query()->latest('id')->value('id')))
            ->handle(app(ShippingOrderService::class), app(AddressJobService::class));
    }

    private function order(array $extra = []): array
    {
        return [
            'to_name' => 'Nguyễn Văn A', 'to_phone' => '0912345678', 'street' => '12 Lê Lợi', 'ward' => null, 'district' => 'Q1',
            'province' => 'HCM', 'raw_address' => '12 Lê Lợi Q1 HCM', 'cod_amount' => 350000,
            'low_confidence_fields' => [], ...$extra,
        ];
    }

    public function test_worker_reads_the_order_and_ghn_ids_are_checked(): void
    {
        [, $token] = $this->dispatcher();
        $id = $this->parse();
        // Job dự phòng chờ 30 giây, chưa gọi API ngay
        Queue::assertPushed(ReadShippingOrderImages::class, 1);
        Queue::assertPushed(ReadShippingOrderImages::class, fn ($job) => $job->orderId === $id && $job->addressJobId && $job->delay->equalTo(now()->addSeconds(30)));

        $job = $this->worker($token, 'GET', '?types=address')->assertOk()->assertJsonPath('data.type', 'address')
            ->assertJsonPath('data.request.order_id', $id)->assertJsonPath('data.request.address_type', 'old')
            ->assertJsonCount(1, 'data.request.images')->json('data');
        $this->worker($token, 'GET', '?types=address')->assertNoContent();

        $areas = "/{$job['id']}/areas?address_type=";
        $this->worker($token, 'GET', $areas.'old')->assertOk()->assertExactJson(['data' => [['id' => 202, 'name' => 'Hồ Chí Minh']]]);
        $this->worker($token, 'GET', $areas.'old&province_id=202')->assertJsonPath('data.0.id', 1442);
        $this->worker($token, 'GET', $areas.'old&province_id=202&district_id=1442')->assertJsonPath('data.1', ['id' => '20102', 'name' => 'Phường Bến Thành']);
        $this->worker($token, 'GET', $areas.'new&province_id=1000001')->assertJsonPath('data.0.name', 'Phường Sài Gòn');

        $this->worker($token, 'POST', "/{$job['id']}", ['status' => 'completed', 'order' => $this->order(['note' => 'Gọi trước']),
            'location' => ['address_type' => 'old', 'province_id' => 202, 'district_id' => 1442, 'ward_code' => '20102', 'street' => '12 Lê Lợi'],
        ])->assertOk()->assertJsonPath('data.result.has_ward', true);

        $order = ShippingOrder::query()->findOrFail($id);
        $this->assertSame('draft', $order->status->value);
        $this->assertSame(['Nguyễn Văn A', '0912345678', '20102', 350000], [$order->to_name, $order->to_phone, $order->to_ward_code, $order->cod_amount]);
        // Bản worker cũ còn gửi ghi chú: bỏ qua, shop tự điền
        $this->assertNull($order->note);
        // Địa chỉ phải tra thêm -> tô vàng để người dùng xem lại
        $this->assertContains('to_ward_code', $order->low_confidence_fields);
        // Không lưu thông tin khách trong bảng việc
        $this->assertSame(['has_ward' => true], AddressJob::query()->findOrFail($job['id'])->result);

        $this->travel(3)->minutes();
        $this->fallback($id);
        $this->assertSame(0, $this->apiReads);
    }

    public function test_made_up_ward_id_is_dropped(): void
    {
        [, $token] = $this->dispatcher();
        $id = $this->parse();
        $jobId = $this->worker($token, 'GET', '')->json('data.id');
        $this->worker($token, 'POST', "/{$jobId}", ['status' => 'completed', 'order' => $this->order(),
            'location' => ['address_type' => 'old', 'province_id' => 202, 'district_id' => 1442, 'ward_code' => '99999'],
        ])->assertOk()->assertJsonPath('data.result.has_ward', false);
        $order = ShippingOrder::query()->findOrFail($id);
        $this->assertNull($order->to_ward_code);
        $this->assertSame(1442, $order->to_district_id);
    }

    public function test_api_is_used_right_away_without_a_running_worker(): void
    {
        $direct = function () {
            $id = $this->parse();
            $this->assertSame(0, AddressJob::query()->count());
            Queue::assertPushed(ReadShippingOrderImages::class, fn ($job) => $job->orderId === $id && ! $job->addressJobId && ! $job->delay);
        };
        $direct();
        $this->dispatcher(online: false);
        $direct();
        $this->dispatcher();
        $this->shop->forceFill(['workers_paused_at' => now()])->save();
        $direct();
    }

    public function test_api_takes_over_a_job_nobody_claimed(): void
    {
        [, $token] = $this->dispatcher();
        $id = $this->parse();
        $this->travel(AddressJob::WAIT_SECONDS)->seconds();
        $this->fallback($id);
        $this->assertSame(1, $this->apiReads);
        $this->assertSame('draft', ShippingOrder::query()->findOrFail($id)->status->value);
        $this->worker($token, 'GET', '')->assertNoContent();
    }

    public function test_fallback_waits_only_for_the_claimed_order_and_takes_over_when_the_worker_dies(): void
    {
        [, $token] = $this->dispatcher();
        $first = $this->parse();
        $second = $this->parse();
        $jobId = $this->worker($token, 'GET', '')->assertJsonPath('data.request.order_id', $first)->json('data.id');

        // Sau 30 giây: đơn 1 worker đang làm -> chờ tiếp; đơn 2 chưa ai nhận -> gọi API dù worker đang bận
        $this->travel(AddressJob::WAIT_SECONDS)->seconds();
        $readFirst = fn () => (new ReadShippingOrderImages($first, $jobId))->handle(app(ShippingOrderService::class), app(AddressJobService::class));
        $readFirst();
        $this->assertSame(0, $this->apiReads);
        Queue::assertPushed(ReadShippingOrderImages::class, fn ($job) => $job->orderId === $first && $job->delay->equalTo(now()->addSeconds(30)));
        $this->fallback($second);
        $this->assertSame(1, $this->apiReads);
        $this->worker($token, 'GET', '')->assertNoContent();

        // Worker chết: hết hạn giữ việc
        $this->travel(AddressJob::LEASE_MINUTES)->minutes();
        $readFirst();
        $this->assertSame(2, $this->apiReads);
        $this->worker($token, 'POST', "/{$jobId}", ['status' => 'completed', 'order' => $this->order()])
            ->assertStatus(409)->assertJsonPath('code', 'JOB_NOT_ASSIGNED');
    }

    public function test_worker_failure_calls_the_api_once(): void
    {
        [, $token] = $this->dispatcher();
        [, $other] = $this->dispatcher();
        $id = $this->parse();
        $jobId = $this->worker($token, 'GET', '')->json('data.id');
        $this->worker($other, 'GET', "/{$jobId}/areas?address_type=old")->assertStatus(409);
        $this->worker($other, 'POST', "/{$jobId}", ['status' => 'failed', 'error_code' => 'X'])->assertStatus(409);

        $this->worker($token, 'POST', "/{$jobId}", ['status' => 'failed', 'error_code' => 'CLAUDE_ERROR'])->assertOk()->assertJsonPath('data.status', 'failed');
        Queue::assertPushed(ReadShippingOrderImages::class, fn ($job) => $job->orderId === $id && ! $job->addressJobId);
        $this->fallback($id);
        $this->assertSame(0, $this->apiReads);
    }

    public function test_deleted_order_is_skipped(): void
    {
        [, $token] = $this->dispatcher();
        $deleted = $this->parse();
        $kept = $this->parse();
        $this->deleteJson("/api/v1/creator/shipping-orders/{$deleted}")->assertNoContent();
        $this->worker($token, 'GET', '')->assertJsonPath('data.request.order_id', $kept);
    }

    public function test_worker_only_gets_orders_of_its_own_shops(): void
    {
        [, $token] = $this->dispatcher();
        $otherShop = $this->creator();
        [$otherWorker, $otherToken] = Worker::register('may-shop-khac', Worker::TYPE_DISPATCH);
        $otherWorker->users()->attach($otherShop->id);
        $otherWorker->forceFill(['last_seen_at' => now()])->save();

        $id = $this->parse();
        // Worker shop khác: không nhận, không xem danh mục, không trả kết quả được, kể cả khi biết mã việc
        $jobId = AddressJob::query()->sole()->id;
        $this->worker($otherToken, 'GET', '?types=address')->assertNoContent();
        $this->worker($otherToken, 'GET', "/{$jobId}/areas?address_type=old")->assertStatus(409);
        $this->worker($otherToken, 'POST', "/{$jobId}", ['status' => 'completed', 'order' => $this->order()])->assertStatus(409);

        $this->worker($token, 'GET', '?types=address')->assertOk()->assertJsonPath('data.request.order_id', $id);
        $this->worker($otherToken, 'POST', "/{$jobId}", ['status' => 'completed', 'order' => $this->order()])->assertStatus(409);
        $this->assertSame('reading', ShippingOrder::query()->findOrFail($id)->status->value);
    }

    public function test_worker_of_another_shop_does_not_count_as_running(): void
    {
        [$worker] = $this->dispatcher();
        $worker->users()->sync([$this->creator()->id]);
        $id = $this->parse();
        $this->assertSame(0, AddressJob::query()->count());
        Queue::assertPushed(ReadShippingOrderImages::class, fn ($job) => $job->orderId === $id && ! $job->addressJobId);
    }
}
