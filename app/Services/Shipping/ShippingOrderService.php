<?php

namespace App\Services\Shipping;

use App\Enums\ShippingOrderStatus;
use App\Exceptions\BusinessException;
use App\Jobs\SyncShippingOrder;
use App\Models\CreatorProfile;
use App\Models\ShippingOrder;
use App\Models\ShippingOrderImage;
use App\Models\User;
use App\Services\MediaStorage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Tạo đơn GHN từ ảnh (note/tao-don-ghn-tu-anh.txt ở repo frontend):
 * tải ảnh -> (job chạy ngầm) AI đọc -> khớp địa chỉ với danh mục GHN (không khớp chắc chắn thì AI tra
 * thêm trên web) -> đơn nháp -> người dùng sửa -> gửi GHN.
 */
class ShippingOrderService
{
    /** Cạnh dài tối đa khi lưu ảnh chat: đủ rõ chữ cho AI đọc ảnh chụp màn hình điện thoại. */
    private const IMAGE_MAX_SIDE = 2400;

    /** Shop không bấm "Cập nhật từ GHN" thì sau ngần này giờ kể từ lần cập nhật cuối máy tự cập nhật. */
    private const AUTO_SYNC_HOURS = 2;

    /** Giữ tiến độ của lượt cập nhật; quá ngần này phút không nhúc nhích thì coi như lượt đã hỏng, bấm lại được. */
    private const SYNC_PROGRESS_MINUTES = 30;

    private const MIME_TYPES = ['webp' => 'image/webp', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png'];

    public function __construct(private MediaStorage $media, private ShippingOrderReader $reader, private ShippingAddressResolver $addresses) {}

    public function ghn(User $user): GhnClient
    {
        $profile = $user->creatorProfile;
        if (! $profile?->hasGhnSettings()) {
            throw BusinessException::ghnSettingsRequired();
        }

        return new GhnClient($profile->ghn_token, (int) $profile->ghn_shop_id);
    }

    public function catalog(User $user): GhnCatalog
    {
        return new GhnCatalog($this->ghn($user));
    }

    /** Gọi thử GHN để kiểm tra token + ShopId rồi mới lưu. */
    public function saveSettings(CreatorProfile $profile, string $token, int $shopId): void
    {
        try {
            $shopIds = (new GhnClient($token, $shopId))->shopIds();
        } catch (GhnException $e) {
            throw ValidationException::withMessages(['token' => $e->isUnauthorized() ? 'Token GHN không đúng hoặc đã hết hạn.' : $e->getMessage()]);
        }
        if (! in_array($shopId, $shopIds, true)) {
            throw ValidationException::withMessages(['shop_id' => 'ShopId không thuộc tài khoản GHN của token này.']);
        }

        $profile->update(['ghn_token' => $token, 'ghn_shop_id' => $shopId]);
    }

    /**
     * Bước 1: lưu ảnh, tạo đơn status reading rồi giao worker điều phối / job chạy ngầm cho AI đọc, không bắt người dùng chờ.
     *
     * @param  UploadedFile[]  $files
     */
    public function createFromImages(User $user, array $files, string $addressType): ShippingOrder
    {
        // Chưa kết nối GHN thì báo ngay, không đợi tới lúc job chạy
        $this->ghn($user);

        $paths = [];
        foreach ($files as $file) {
            [$paths[]] = $this->media->storeOptimizedImage($file, MediaStorage::datedDirectory("shipping-orders/{$user->id}"), [self::IMAGE_MAX_SIDE]);
        }

        return DB::transaction(function () use ($user, $addressType, $paths) {
            $order = ShippingOrder::query()->create([
                'user_id' => $user->id,
                'status' => ShippingOrderStatus::Reading,
                'address_type' => $addressType,
                'item_name' => ShippingOrder::DEFAULT_ITEM_NAME,
                'weight' => ShippingOrder::DEFAULT_WEIGHT,
                'required_note' => ShippingOrder::DEFAULT_REQUIRED_NOTE,
            ]);
            foreach ($paths as $i => $path) {
                $order->images()->create(['path' => $path, 'position' => $i]);
            }
            AddressJobService::start($user, $order);

            return $order;
        });
    }

    /**
     * Bước 2-4 (job ReadShippingOrderImages): AI đọc ảnh, khớp địa chỉ, chuyển đơn sang nháp.
     * AI không đọc được -> vẫn thành nháp với các trường trống. Đơn đã bị xoá / không còn reading -> bỏ qua.
     */
    public function readImages(int $orderId): void
    {
        $order = ShippingOrder::query()->with(['images', 'user.creatorProfile'])->find($orderId);
        if ($order?->status !== ShippingOrderStatus::Reading) {
            return;
        }

        $images = $order->images->map(function (ShippingOrderImage $image) {
            $extension = strtolower(pathinfo($image->path, PATHINFO_EXTENSION));

            return ['contents' => $this->media->get($image->path), 'mime' => self::MIME_TYPES[$extension] ?? 'image/jpeg'];
        })->all();

        $ai = $this->reader->read($images) ?? [];
        $this->saveDraft($order->id, $this->draftFields($this->catalog($order->user), $order->address_type, $ai, $this->addresses));
    }

    /** Kết quả skill /doc-don-ghn của worker -> các cột của đơn nháp, kiểm tra như kết quả Claude API. */
    public function fieldsFromWorker(ShippingOrder $order, array $ai, ?array $location): array
    {
        return $this->draftFields($this->catalog($order->user), $order->address_type, $ai, new GivenAddressResolver($location));
    }

    /** Đơn đang đọc ảnh -> nháp. Người dùng xoá đơn trong lúc AI đọc -> không còn đơn để cập nhật. */
    public function saveDraft(int $orderId, array $fields): void
    {
        ShippingOrder::query()
            ->whereKey($orderId)
            ->where('status', ShippingOrderStatus::Reading)
            ->first()
            ?->update([...$fields, 'status' => ShippingOrderStatus::Draft]);
    }

    /**
     * Sửa đơn nháp / đơn lỗi: gửi trường nào sửa trường đó. Tỉnh / quận / phường gửi theo id (code), tên lấy từ
     * danh mục GHN. Đổi cấp trên mà không gửi cấp dưới -> cấp dưới bị xoá để chọn lại.
     */
    public function update(User $user, ShippingOrder $order, array $data): ShippingOrder
    {
        $this->ensureEditable($order);
        $this->fillChanges($user, $order, $data);
        $order->save();

        return $order;
    }

    /** Điền các trường người dùng sửa vào đơn (chưa lưu). */
    private function fillChanges(User $user, ShippingOrder $order, array $data): void
    {
        $location = array_intersect_key($data, array_flip(['address_type', 'to_province_id', 'to_district_id', 'to_ward_code']));
        if ($location) {
            $data = [...$data, ...$this->resolveLocation($user, $order, $location)];
        }

        // Người dùng đã sửa trường nào thì bỏ tô vàng trường đó
        $edited = array_keys($data);
        $order->fill($data);
        $order->low_confidence_fields = array_values(array_diff($order->low_confidence_fields ?? [], $edited));
    }

    /** Bước 5: gửi đơn sang GHN. GHN từ chối -> đơn failed (sửa rồi gửi lại được) + 422 lời báo của GHN. */
    public function submit(User $user, ShippingOrder $order, int $paymentTypeId): ShippingOrder
    {
        $this->ensureEditable($order);
        $this->ensureComplete($order);
        $ghn = $this->ghn($user);

        $order->update(['payment_type_id' => $paymentTypeId]);

        try {
            $result = $ghn->createOrder($this->payload($order));
        } catch (GhnException $e) {
            $order->update(['status' => ShippingOrderStatus::Failed, 'error_message' => $e->getMessage()]);
            throw BusinessException::ghnError($e->getMessage());
        }

        $order->update([
            'status' => ShippingOrderStatus::Submitted,
            // Chốt số đã khai với GHN, từ đây không đổi theo tiền thu hộ nữa
            'insurance_value' => $order->insuranceValue(),
            'ghn_order_code' => $result['order_code'],
            'ghn_status' => ShippingOrder::GHN_READY_TO_PICK,
            'shipping_fee' => $result['total_fee'],
            'expected_delivery_time' => $result['expected_delivery_time'],
            'error_message' => null,
            'submitted_at' => now(),
        ]);

        return $order;
    }

    /**
     * Sửa đơn đã gửi GHN còn chờ / đang lấy hàng: gửi phần thay đổi sang GHN trước, GHN nhận thì mới lưu ở a51.
     * Tiền thu hộ đổi bằng API riêng của GHN, nên có thể lưu được phần còn lại mà tiền thu hộ bị từ chối.
     */
    public function updateSubmitted(User $user, ShippingOrder $order, array $data): ShippingOrder
    {
        $ghn = $this->ghn($user);
        $this->refreshStatus($ghn, $order);
        $this->ensureBeforePickup($order);

        $before = $this->payload($order);
        $oldCod = $order->cod_amount;
        $this->fillChanges($user, $order, $data);
        $this->ensureComplete($order);
        $changes = $this->changedPayload($before, $this->payload($order));
        $newCod = (int) $order->cod_amount;

        try {
            if ($changes) {
                $ghn->updateOrder($order->ghn_order_code, $changes);
            }
        } catch (GhnException $e) {
            throw BusinessException::ghnError($e->getMessage());
        }
        // Lưu ngay phần GHN đã nhận, tiền thu hộ chờ lần gọi sau
        $order->cod_amount = $oldCod;
        $order->save();

        $codError = null;
        if ($newCod !== $oldCod) {
            try {
                $ghn->updateCod($order->ghn_order_code, $newCod);
                $order->update(['cod_amount' => $newCod]);
            } catch (GhnException $e) {
                $codError = $e->getMessage();
            }
        }

        if ($changes || $order->cod_amount !== $oldCod) {
            $this->refreshFee($ghn, $order, retry: true);
        }
        if ($codError !== null) {
            throw $changes ? BusinessException::ghnCodNotUpdated($codError) : BusinessException::ghnError($codError);
        }

        return $order;
    }

    /** Huỷ đơn đã gửi GHN còn chờ / đang lấy hàng. Đơn đã huỷ sẵn bên GHN thì chỉ cập nhật trạng thái ở a51. */
    public function cancel(User $user, ShippingOrder $order, string $reasonCode): ShippingOrder
    {
        $ghn = $this->ghn($user);
        $this->refreshStatus($ghn, $order);
        if ($order->ghn_status === ShippingOrder::GHN_CANCELLED) {
            return $order;
        }
        $this->ensureBeforePickup($order);

        try {
            $ghn->cancelOrder($order->ghn_order_code, $reasonCode);
        } catch (GhnException $e) {
            throw BusinessException::ghnError($e->getMessage());
        }
        $order->update(['ghn_status' => ShippingOrder::GHN_CANCELLED]);

        return $order;
    }

    /**
     * Xếp hàng lấy lại trạng thái, tiền thu hộ, phí ship từ GHN cho mọi đơn đã gửi, không giới hạn ngày, trừ đơn
     * đã giao / đã hoàn hàng / đã huỷ (ShippingOrder::GHN_FINISHED). Job SyncShippingOrder làm lần lượt từng đơn.
     * Lượt trước chưa xong thì không xếp thêm, trả về tiến độ của lượt đó.
     *
     * @return array{running: bool, total: int, done: int, updated: int, failed: int, error: string|null}
     */
    public function startSync(User $user): array
    {
        $this->ghn($user); // chưa kết nối GHN thì báo ngay

        $current = $this->syncProgress($user->id);
        if ($current && $current['running']) {
            return $current;
        }

        $ids = $this->unfinishedOrders()->where('user_id', $user->id)->orderBy('id')->pluck('id')->all();
        $run = ['id' => (string) Str::uuid(), 'running' => $ids !== [], 'total' => count($ids), 'done' => 0, 'updated' => 0, 'failed' => 0, 'error' => null];
        Cache::forget($this->progressKey($user->id));
        // add: 2 lần bấm cùng lúc chỉ 1 lượt được xếp hàng
        if (Cache::add($this->progressKey($user->id), $run, now()->addMinutes(self::SYNC_PROGRESS_MINUTES))) {
            $this->markSynced($user->id);
            if ($ids) {
                SyncShippingOrder::dispatch($user->id, $run['id'], $ids);
            }
        }

        return $this->syncProgress($user->id);
    }

    /** Tiến độ lượt cập nhật đang chạy / vừa xong, null = không có. error: lời báo của GHN khi mọi đơn đều lỗi. */
    public function syncProgress(int $userId): ?array
    {
        $run = Cache::get($this->progressKey($userId));

        return $run ? array_diff_key($run, ['id' => true]) : null;
    }

    /** Lượt này còn là lượt hiện tại của shop không (đã bị lượt khác thay / xoá cache thì job cũ dừng). */
    public function isCurrentSync(int $userId, string $runId): bool
    {
        return (Cache::get($this->progressKey($userId))['id'] ?? null) === $runId;
    }

    /**
     * Cập nhật 1 đơn từ GHN. GHN không trả tiền thu hộ / phí ship thì giữ số cũ.
     *
     * @return bool đơn có thay đổi
     *
     * @throws GhnException|BusinessException
     */
    public function syncOrder(int $userId, int $orderId): bool
    {
        // Đơn có thể đã được huỷ / giao xong trong lúc chờ tới lượt
        $order = $this->unfinishedOrders()->where('user_id', $userId)->find($orderId);
        if (! $order) {
            return false;
        }
        $ghn = $this->ghn($order->user);
        $detail = $ghn->orderDetail($order->ghn_order_code);

        $fee = $message = null;
        try {
            $fee = $ghn->orderFee($order->ghn_order_code);
        } catch (GhnException $e) {
            $message = $e->getMessage();
        }
        if ($fee === null) {
            Log::warning('GHN returned no shipping fee', ['order' => $order->id, 'ghn_status' => $detail['status'], 'message' => $message]);
        }

        $order->fill([
            'ghn_status' => $detail['status'],
            'cod_amount' => $detail['cod_amount'] ?? $order->cod_amount,
            'shipping_fee' => $fee ?? $order->shipping_fee,
        ]);
        $changed = $order->isDirty();
        $order->save();

        return $changed;
    }

    /** Ghi nhận xong 1 đơn của lượt; hết đơn thì kết thúc lượt. */
    public function recordSync(int $userId, bool $changed, ?string $error, bool $last): void
    {
        $run = Cache::get($this->progressKey($userId));
        if (! $run) {
            return;
        }
        $run['done']++;
        $run['updated'] += $changed ? 1 : 0;
        $run['failed'] += $error === null ? 0 : 1;
        $run['running'] = ! $last;
        // Chỉ báo lỗi chung khi mọi đơn đều lỗi (vd token hết hạn)
        $run['error'] = $last && $run['failed'] === $run['total'] ? $error : null;
        Cache::put($this->progressKey($userId), $run, now()->addMinutes(self::SYNC_PROGRESS_MINUTES));
        $this->markSynced($userId);
    }

    /**
     * Tự cập nhật các shop còn đơn chưa xong mà đã AUTO_SYNC_HOURS giờ chưa cập nhật (bấm tay cũng tính).
     * Shop lỗi thì ghi log, chờ lượt sau, không ảnh hưởng shop khác.
     *
     * @return int số shop đã xếp hàng
     */
    public function autoSyncStatuses(): int
    {
        $synced = 0;
        foreach ($this->unfinishedOrders()->distinct()->pluck('user_id') as $userId) {
            if (Cache::has($this->syncedKey($userId))) {
                continue;
            }
            $user = User::query()->with('creatorProfile')->find($userId);
            try {
                if (! $user?->creatorProfile?->hasGhnSettings()) {
                    continue;
                }
                $this->startSync($user);
                $synced++;
            } catch (\Throwable $e) {
                Log::warning('GHN auto sync failed', ['user' => $userId, 'message' => $e->getMessage()]);
                $this->markSynced($userId);
            }
        }

        return $synced;
    }

    /** Đơn đã gửi GHN mà chưa giao / hoàn / huỷ xong. */
    private function unfinishedOrders(): Builder
    {
        return ShippingOrder::query()
            ->where('status', ShippingOrderStatus::Submitted)
            ->whereNotNull('ghn_order_code')
            // Đơn chưa có trạng thái GHN (null) vẫn phải lấy: NOT IN của SQL bỏ qua null
            ->where(fn ($q) => $q->whereNull('ghn_status')->orWhereNotIn('ghn_status', ShippingOrder::GHN_FINISHED));
    }

    private function markSynced(int $userId): void
    {
        Cache::put($this->syncedKey($userId), true, now()->addHours(self::AUTO_SYNC_HOURS));
    }

    private function progressKey(int $userId): string
    {
        return "ghn-orders-sync:{$userId}";
    }

    private function syncedKey(int $userId): string
    {
        return "ghn-orders-synced:{$userId}";
    }

    /** Xoá được cả đơn đang đọc ảnh (job gặp đơn đã xoá thì bỏ qua). */
    public function delete(ShippingOrder $order): void
    {
        if ($order->status === ShippingOrderStatus::Submitted) {
            throw BusinessException::invalidState('Đơn đã được gửi sang GHN, không xoá được nữa.');
        }
        $paths = $order->images()->pluck('path');
        $order->delete();
        $paths->each(fn ($path) => $this->media->delete($path));
    }

    /**
     * Kết quả AI -> các cột của đơn nháp. Phần địa chỉ không khớp danh mục, phải tra thêm hoặc phải đổi loại
     * địa chỉ cũ / mới -> tô vàng. Ghi chú cho shipper để trống, shop tự điền.
     */
    private function draftFields(GhnCatalog $catalog, string $addressType, array $ai, ShippingAddressResolver $resolver): array
    {
        ['match' => $match, 'check' => $low] = $this->locate($catalog, $addressType, $ai, $resolver);
        $addressType = $match['address_type'];

        foreach ($ai['low_confidence_fields'] ?? [] as $field) {
            $low = [...$low, ...($field === 'address' ? $this->locationFields($addressType, withStreet: true) : [$field])];
        }

        $cod = $ai['cod_amount'] ?? null;

        return [
            'address_type' => $addressType,
            'to_name' => self::clean($ai['to_name'] ?? null, 255),
            'to_phone' => self::phone($ai['to_phone'] ?? null),
            'to_address' => self::clean(($match['street'] ?? null) ?: ($ai['street'] ?? null), 500),
            'to_province_id' => $match['province']['id'] ?? null,
            'to_province_name' => $match['province']['name'] ?? null,
            'to_district_id' => $match['district']['id'] ?? null,
            'to_district_name' => $match['district']['name'] ?? null,
            'to_ward_code' => $match['ward']['code'] ?? null,
            'to_ward_name' => $match['ward']['name'] ?? null,
            'raw_address' => self::clean($ai['raw_address'] ?? null, 2000),
            'cod_amount' => is_int($cod) && $cod >= 0 ? min($cod, ShippingOrder::MAX_COD) : 0,
            'low_confidence_fields' => array_values(array_unique(array_intersect($low, ShippingOrder::AI_FIELDS))),
        ];
    }

    /**
     * Địa chỉ AI đọc được -> tỉnh / quận / phường của GHN. Khách ghi kiểu nào (có quận = cũ, không quận = mới) thì
     * theo kiểu đó, kể cả khi người dùng chọn loại kia. Không khớp đủ các cấp hoặc AI đọc không chắc -> tra thêm.
     *
     * @return array{match: array{address_type: string, province: ?array, district: ?array, ward: ?array}, check: string[]} check: các trường cần tô vàng
     */
    private function locate(GhnCatalog $catalog, string $addressType, array $ai, ShippingAddressResolver $resolver): array
    {
        $chosen = ['address_type' => $addressType, 'province' => null, 'district' => null, 'ward' => null];
        $address = array_filter(array_intersect_key($ai, array_flip(['street', 'ward', 'district', 'province', 'raw_address'])), filled(...));
        if (! $address) {
            return ['match' => $chosen, 'check' => []];
        }

        try {
            $match = fn (string $type) => ['address_type' => $type]
                + $catalog->match($type, $address['province'] ?? null, $address['district'] ?? null, $address['ward'] ?? null);

            $writtenType = isset($address['district']) ? ShippingOrder::ADDRESS_OLD : ShippingOrder::ADDRESS_NEW;
            $written = $match($writtenType);
            $complete = $written['ward'] !== null;
            if ($complete && ! in_array('address', $ai['low_confidence_fields'] ?? [], true)) {
                return ['match' => $written, 'check' => $writtenType === $addressType ? [] : $this->locationFields($writtenType)];
            }
            $chosen = $complete || $writtenType === $addressType ? $written : $match($addressType);
        } catch (GhnException $e) {
            Log::warning('GHN catalog match failed', ['message' => $e->getMessage()]);

            return ['match' => $chosen, 'check' => $this->locationFields($addressType)];
        }

        // Có phường là đủ địa chỉ; tra thêm mà ra ít cấp hơn thì giữ kết quả khớp tên
        $levels = fn (array $m) => $m['ward'] ? 3 : count(array_filter([$m['province'], $m['district']]));

        // Còn trống phường (trống quận / tỉnh thì phường cũng trống) thì tra lại bằng model mạnh hơn
        $resolved = null;
        foreach ([false, true] as $strong) {
            $found = $resolver->resolve($catalog, $addressType, $address, $strong);
            if ($found && $complete && $this->isOldNamesake($written, $found, $address)) {
                $found = [...$written, 'street' => $found['street'] ?? null];
            }
            if ($found && $found['ward'] && blank($address['ward'] ?? null)) {
                $found = $this->withoutGuessedWard($catalog, $found, $chosen, $address);
            }
            if ($found && (! $resolved || $levels($found) > $levels($resolved))) {
                $resolved = $found;
            }
            if ($resolved['ward'] ?? $chosen['ward']) {
                break;
            }
        }

        if ($resolved && $levels($resolved) >= $levels($chosen)) {
            return ['match' => $resolved, 'check' => $this->locationFields($resolved['address_type'])];
        }

        // Giữ kết quả khớp tên: tô vàng cấp còn thiếu; khách ghi có quận mà chỉ khớp được loại mới thì tô hết
        $fields = $this->locationFields($chosen['address_type']);
        $columns = ['to_province_id' => 'province', 'to_district_id' => 'district', 'to_ward_code' => 'ward'];

        return ['match' => $chosen, 'check' => $chosen['ward'] && $chosen['address_type'] !== $writtenType
            ? $fields
            : array_filter($fields, fn ($field) => ! $chosen[$columns[$field]])];
    }

    /**
     * Khách ghi "Hồng Sơn, Hà Nội" (không quận / huyện) khớp đúng 1 xã mới, mà tra ra xã cũ cùng tên: xã cũ chỉ là một
     * phần của xã mới, thôn khách ghi có thể thuộc xã cũ khác đã gộp vào -> phải lấy xã mới. Trừ khi câu khách ghi có
     * tên quận / huyện đó (AI đọc ảnh tách sót).
     */
    private function isOldNamesake(array $written, array $resolved, array $address): bool
    {
        if ($written['address_type'] !== ShippingOrder::ADDRESS_NEW || $resolved['address_type'] !== ShippingOrder::ADDRESS_OLD
            || ! $resolved['ward'] || ! $resolved['district']) {
            return false;
        }
        $text = ' '.GhnCatalog::normalize(implode(' ', $address)).' ';

        return GhnCatalog::normalize($resolved['ward']['name']) === GhnCatalog::normalize($written['ward']['name'])
            && ! str_contains($text, ' '.GhnCatalog::normalize($resolved['district']['name']).' ');
    }

    /**
     * Khách không ghi phường mà phường tra ra trùng tên đường ("đường Hoàng Mai, Hà Nội") hoặc tên quận / huyện
     * ("Bùi Đình Tuý, Bình Thạnh") khách ghi: chỉ là trùng tên, bỏ phường để người dùng chọn. Tên thành phố cũ đi với
     * tỉnh mới ("Rạch Giá, An Giang") không bị bỏ vì tỉnh cũ An Giang không có Rạch Giá.
     *
     * @return ?array null = dùng kết quả khớp tên
     */
    private function withoutGuessedWard(GhnCatalog $catalog, array $resolved, array $chosen, array $address): ?array
    {
        $ward = GhnCatalog::normalize($resolved['ward']['name']);
        $name = preg_quote($ward, '/');
        $text = GhnCatalog::normalize(($address['raw_address'] ?? null) ?: implode(' ', $address));
        $mentions = preg_match_all("/\b{$name}\b/", $text);
        // Tên phường không có trong câu khách ghi (tìm được trên web), hoặc khách ghi rõ "phường X"
        if (! $mentions || preg_match("/\b(phuong|xa|thi tran|p|x|tt)\s+{$name}\b/", $text)) {
            return $resolved;
        }

        $asStreet = preg_match_all("/\b(duong|(?<!thanh )pho|ngo|ngach|hem|\d+[a-z]?)\s+{$name}\b/", $text);
        if ($asStreet === $mentions) {
            return $resolved['address_type'] === ShippingOrder::ADDRESS_NEW && $chosen['province'] ? null : [...$resolved, 'ward' => null];
        }

        try {
            $province = $catalog->match(ShippingOrder::ADDRESS_OLD, $address['province'] ?? $resolved['province']['name'], null, null)['province'];
            foreach ($province ? $catalog->districts($province['id']) : [] as $district) {
                if (GhnCatalog::normalize($district['name']) === $ward) {
                    return ['address_type' => ShippingOrder::ADDRESS_OLD, 'street' => $resolved['street'] ?? null,
                        'province' => $province, 'district' => $district, 'ward' => null];
                }
            }
        } catch (GhnException $e) {
            Log::warning('GHN catalog match failed', ['message' => $e->getMessage()]);

            return [...$resolved, 'ward' => null];
        }

        return $resolved;
    }

    /** @return string[] */
    private function locationFields(string $addressType, bool $withStreet = false): array
    {
        return array_values(array_filter([
            $withStreet ? 'to_address' : null,
            'to_province_id',
            $addressType === ShippingOrder::ADDRESS_OLD ? 'to_district_id' : null,
            'to_ward_code',
        ]));
    }

    /** Tỉnh / quận / phường mới -> id + tên theo danh mục GHN. */
    private function resolveLocation(User $user, ShippingOrder $order, array $input): array
    {
        $catalog = $this->catalog($user);
        $type = $input['address_type'] ?? $order->address_type;
        $typeChanged = $type !== $order->address_type;

        $provinceId = array_key_exists('to_province_id', $input) ? $input['to_province_id'] : ($typeChanged ? null : $order->to_province_id);
        $provinceChanged = $typeChanged || (int) $provinceId !== (int) $order->to_province_id;
        $districtId = $type === ShippingOrder::ADDRESS_NEW ? null
            : (array_key_exists('to_district_id', $input) ? $input['to_district_id'] : ($provinceChanged ? null : $order->to_district_id));
        $districtChanged = $provinceChanged || (int) $districtId !== (int) $order->to_district_id;
        $wardCode = array_key_exists('to_ward_code', $input) ? $input['to_ward_code'] : ($districtChanged ? null : $order->to_ward_code);

        try {
            $province = $provinceId ? GhnCatalog::byKey($catalog->provinces($type), $provinceId) : null;
            if ($provinceId && ! $province) {
                throw ValidationException::withMessages(['to_province_id' => 'Tỉnh / thành phố không hợp lệ.']);
            }
            $district = $districtId && $province ? GhnCatalog::byKey($catalog->districts($province['id']), $districtId) : null;
            if ($districtId && ! $district) {
                throw ValidationException::withMessages(['to_district_id' => 'Quận / huyện không hợp lệ.']);
            }
            $parent = $type === ShippingOrder::ADDRESS_NEW ? $province : $district;
            $ward = $wardCode && $parent ? GhnCatalog::byKey($catalog->wards($type, $parent['id']), $wardCode) : null;
            if ($wardCode && ! $ward) {
                throw ValidationException::withMessages(['to_ward_code' => 'Phường / xã không hợp lệ.']);
            }
        } catch (GhnException $e) {
            throw BusinessException::ghnError($e->getMessage());
        }

        return [
            'address_type' => $type,
            'to_province_id' => $province['id'] ?? null,
            'to_province_name' => $province['name'] ?? null,
            'to_district_id' => $district['id'] ?? null,
            'to_district_name' => $district['name'] ?? null,
            'to_ward_code' => $ward['code'] ?? null,
            'to_ward_name' => $ward['name'] ?? null,
        ];
    }

    private function ensureEditable(ShippingOrder $order): void
    {
        if ($order->status === ShippingOrderStatus::Reading) {
            throw BusinessException::invalidState('AI đang đọc ảnh, vui lòng chờ trong giây lát.');
        }
        if (! $order->status->isEditable()) {
            throw BusinessException::invalidState('Đơn đã được gửi sang GHN, không sửa được nữa.');
        }
    }

    /** Hỏi GHN trạng thái mới nhất: trạng thái lưu ở a51 có thể đã cũ, shipper lấy hàng rồi. */
    private function refreshStatus(GhnClient $ghn, ShippingOrder $order): void
    {
        if ($order->status !== ShippingOrderStatus::Submitted) {
            throw BusinessException::invalidState('Đơn chưa được gửi sang GHN.');
        }

        try {
            $order->update(['ghn_status' => $ghn->currentStatus($order->ghn_order_code)]);
        } catch (GhnException $e) {
            throw BusinessException::ghnError($e->getMessage());
        }
    }

    private function ensureBeforePickup(ShippingOrder $order): void
    {
        if (! in_array($order->ghn_status, ShippingOrder::GHN_BEFORE_PICKUP, true)) {
            throw BusinessException::invalidState('Đơn đã được lấy hàng hoặc đã kết thúc nên không sửa / huỷ được nữa.');
        }
    }

    /**
     * Lấy lại phí ship, ngày giao. Không lấy được thì giữ số cũ.
     * retry: vừa sửa đơn xong, GHN có thể chưa tính lại phí -> chờ một chút rồi hỏi lại 1 lần.
     */
    private function refreshFee(GhnClient $ghn, ShippingOrder $order, bool $retry = false): void
    {
        try {
            $result = $ghn->feeAndLeadtime($order->ghn_order_code);
            if ($result['total_fee'] === null && $retry) {
                Sleep::for(2)->seconds();
                $result = $ghn->feeAndLeadtime($order->ghn_order_code);
            }
        } catch (GhnException $e) {
            Log::warning('GHN fee refresh failed', ['order' => $order->id, 'message' => $e->getMessage()]);

            return;
        }
        if ($result['total_fee'] === null) {
            Log::warning('GHN returned no shipping fee', ['order' => $order->id, 'ghn_status' => $order->ghn_status]);
        }
        $order->update(array_filter([
            'shipping_fee' => $result['total_fee'],
            'expected_delivery_time' => $result['expected_delivery_time'],
        ], fn ($value) => $value !== null));
    }

    /** Thiếu trường bắt buộc -> 422 theo từng trường, chưa gọi GHN. */
    private function ensureComplete(ShippingOrder $order): void
    {
        $errors = array_filter([
            'to_name' => blank($order->to_name) ? 'Vui lòng nhập tên người nhận.' : null,
            'to_phone' => ! preg_match('/^0\d{9,10}$/', (string) $order->to_phone) ? 'Số điện thoại không hợp lệ.' : null,
            'to_address' => blank($order->to_address) ? 'Vui lòng nhập số nhà, tên đường.' : null,
            'to_province_id' => blank($order->to_province_name) ? 'Vui lòng chọn tỉnh / thành phố.' : null,
            'to_district_id' => ! $order->isNewAddress() && blank($order->to_district_name) ? 'Vui lòng chọn quận / huyện.' : null,
            'to_ward_code' => blank($order->to_ward_name) ? 'Vui lòng chọn phường / xã.' : null,
        ]);
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function payload(ShippingOrder $order): array
    {
        $new = $order->isNewAddress();
        $fullAddress = implode(', ', array_filter([$order->to_address, $order->to_ward_name, $order->to_district_name, $order->to_province_name]));

        return array_filter([
            'client_order_code' => $order->clientOrderCode(),
            'payment_type_id' => $order->payment_type_id,
            'required_note' => $order->required_note,
            'note' => $order->note,
            'to_name' => $order->to_name,
            'to_phone' => $order->to_phone,
            'to_address' => $fullAddress,
            'is_new_to_address' => $new,
            'to_province_name' => $order->to_province_name,
            'to_district_name' => $new ? null : $order->to_district_name,
            'to_ward_name' => $order->to_ward_name,
            // Địa chỉ cũ: gửi kèm id / code GHN để khớp chắc chắn
            'to_district_id' => $new ? null : $order->to_district_id,
            'to_ward_code' => $new ? null : $order->to_ward_code,
            'cod_amount' => $order->cod_amount,
            'cod_failed_amount' => $order->codFailedAmount(),
            'insurance_value' => $order->insuranceValue(),
            'weight' => $order->weight,
            'service_type_id' => 2,
            'content' => $order->item_name,
            'items' => [['name' => $order->item_name, 'quantity' => 1, 'weight' => $order->weight]],
        ], fn ($value) => $value !== null && $value !== '');
    }

    /** Phần khác nhau giữa 2 payload, để gửi API sửa đơn của GHN (trường không gửi thì GHN giữ nguyên). */
    private function changedPayload(array $before, array $after): array
    {
        // Tiền thu hộ đổi bằng API riêng
        unset($before['cod_amount'], $after['cod_amount']);

        $changes = array_filter($after, fn ($value, $key) => $value !== ($before[$key] ?? null), ARRAY_FILTER_USE_BOTH);

        // Đổi địa chỉ thì gửi đủ cả cụm. Địa chỉ mới không có quận: gửi rỗng để GHN bỏ quận cũ
        $address = ['to_address', 'is_new_to_address', 'to_province_name', 'to_district_name', 'to_ward_name', 'to_district_id', 'to_ward_code'];
        if (array_intersect_key($changes, array_flip($address))) {
            $changes = [...$changes, ...array_intersect_key($after, array_flip($address))];
            $changes['to_district_name'] ??= '';
        }
        // payload() bỏ trường trống: người dùng xoá ghi chú thì phải gửi rỗng
        if (isset($before['note']) && ! isset($after['note'])) {
            $changes['note'] = '';
        }

        return $changes;
    }

    private static function clean(?string $value, int $max): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }

    /** Chỉ giữ chữ số, +84 / 84 -> 0. */
    private static function phone(?string $value): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $value);
        if (str_starts_with($digits, '84') && strlen($digits) >= 11) {
            $digits = '0'.substr($digits, 2);
        }

        return $digits === '' ? null : substr($digits, 0, 20);
    }
}
