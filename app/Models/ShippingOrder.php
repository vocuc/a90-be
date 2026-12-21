<?php

namespace App\Models;

use App\Enums\ShippingOrderStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Đơn vận chuyển GHN tạo từ ảnh chat giữa người bán và người mua.
 * address_type: old (tỉnh -> quận -> phường) | new (tỉnh -> phường, không có quận).
 */
class ShippingOrder extends Model
{
    public const ADDRESS_OLD = 'old';

    public const ADDRESS_NEW = 'new';

    public const ADDRESS_TYPES = [self::ADDRESS_OLD, self::ADDRESS_NEW];

    public const DEFAULT_ITEM_NAME = 'Giày dép';

    /** Gram. */
    public const DEFAULT_WEIGHT = 1000;

    /** Dưới 20kg: GHN dùng service_type_id = 2, chỉ cần khối lượng tổng. */
    public const MAX_WEIGHT = 19999;

    /** Giới hạn COD của GHN (VND). */
    public const MAX_COD = 50_000_000;

    /** Giá trị hàng hoá khai với GHN tối đa (VND). */
    public const MAX_INSURANCE = 5_000_000;

    public const MAX_IMAGES = 10;

    public const REQUIRED_NOTES = ['CHOXEMHANGKHONGTHU', 'CHOTHUHANG', 'KHONGCHOXEMHANG'];

    public const DEFAULT_REQUIRED_NOTE = 'CHOXEMHANGKHONGTHU';

    /** 1 = shop trả ship, 2 = khách trả ship. */
    public const PAYMENT_TYPES = [1, 2];

    public const BUYER_PAYS = 2;

    /** Giao thất bại thu khách (VND), chỉ khi khách trả ship; shop trả ship thì 0. */
    public const COD_FAILED_AMOUNT = 25_000;

    /** Trạng thái GHN: vừa tạo đơn, chờ lấy hàng. */
    public const GHN_READY_TO_PICK = 'ready_to_pick';

    /** Trạng thái GHN còn cho sửa / huỷ đơn đã gửi: chờ lấy hàng, đang lấy hàng. */
    public const GHN_BEFORE_PICKUP = [self::GHN_READY_TO_PICK, 'picking', 'money_collect_picking'];

    public const GHN_CANCELLED = 'cancel';

    /** Trạng thái GHN đã xong (đã giao, đã hoàn hàng, đã huỷ): nút "Cập nhật từ GHN" không hỏi lại nữa. */
    public const GHN_FINISHED = ['delivered', 'returned', self::GHN_CANCELLED];

    /** Mã lý do huỷ GHN nhận từ người gửi (https://developer.ghn.vn/vi/docs/order/cancel). */
    public const CANCEL_REASONS = ['GHN-CO001', 'GHN-CO002', 'GHN-CO003', 'GHN-CANCEL-OTHER'];

    /**
     * Nhóm lọc trang danh sách: đơn chưa gửi theo trạng thái của mình, đơn đã gửi theo trạng thái GHN, các mã GHN cùng chữ
     * gộp 1 nhóm như nhãn ở FE (https://developer.ghn.vn/en/docs/master-data/order-status.md).
     * Đã gửi mà chưa có mã GHN -> "submitted"; mã GHN chưa có trong bảng -> "other".
     */
    public const GHN_GROUPS = [
        'ready_to_pick' => ['ready_to_pick'],
        'picking' => ['picking', 'money_collect_picking'],
        'picked' => ['picked'],
        'storing' => ['storing'],
        'sorting' => ['sorting'],
        'transporting' => ['transporting'],
        'delivering' => ['delivering', 'money_collect_delivering'],
        'delivered' => ['delivered'],
        'delivery_fail' => ['delivery_fail'],
        'waiting_to_return' => ['waiting_to_return', 'return'],
        'returning' => ['return_transporting', 'return_sorting', 'returning'],
        'return_fail' => ['return_fail'],
        'returned' => ['returned'],
        'cancel' => ['cancel'],
        'exception' => ['exception'],
        'lost' => ['lost'],
        'damage' => ['damage'],
        'scrap' => ['scrap'],
    ];

    public const GROUP_SUBMITTED = 'submitted';

    public const GROUP_OTHER = 'other';

    /** Mọi nhóm lọc, theo thứ tự tab chủ shop chốt 2026-12-18: nháp, chờ lấy, đang lấy, đã gửi chưa có mã, rồi các nhóm còn lại. */
    public static function groups(): array
    {
        $first = [ShippingOrderStatus::Draft->value, 'ready_to_pick', 'picking', self::GROUP_SUBMITTED];
        $rest = [ShippingOrderStatus::Reading->value, ShippingOrderStatus::Failed->value, ...array_keys(self::GHN_GROUPS), self::GROUP_OTHER];

        return [...$first, ...array_values(array_diff($rest, $first))];
    }

    public static function groupOf(string $status, ?string $ghnStatus): string
    {
        if ($status !== ShippingOrderStatus::Submitted->value) {
            return $status;
        }
        if ($ghnStatus === null || $ghnStatus === '') {
            return self::GROUP_SUBMITTED;
        }
        foreach (self::GHN_GROUPS as $group => $codes) {
            if (in_array($ghnStatus, $codes, true)) {
                return $group;
            }
        }

        return self::GROUP_OTHER;
    }

    /** Các trường AI có thể đánh dấu "không chắc" (FE tô vàng). */
    public const AI_FIELDS = ['to_name', 'to_phone', 'to_address', 'to_province_id', 'to_district_id', 'to_ward_code', 'cod_amount'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'status' => ShippingOrderStatus::class,
            'low_confidence_fields' => 'array',
            'expected_delivery_time' => 'datetime',
            'submitted_at' => 'datetime',
        ];
    }

    public function isNewAddress(): bool
    {
        return $this->address_type === self::ADDRESS_NEW;
    }

    /** Tiền thu khách khi giao thất bại (GHN cod_failed_amount). */
    public function codFailedAmount(): int
    {
        return (int) $this->payment_type_id === self::BUYER_PAYS ? self::COD_FAILED_AMOUNT : 0;
    }

    /**
     * Giá trị hàng hoá khai với GHN (insurance_value). Chưa sửa thì theo tiền thu hộ, tối đa MAX_INSURANCE;
     * đơn đã gửi mà không có số là đơn cũ chưa khai (GHN tính 0).
     */
    public function insuranceValue(): int
    {
        $default = $this->status === ShippingOrderStatus::Submitted ? 0 : min((int) $this->cod_amount, self::MAX_INSURANCE);

        return (int) ($this->insurance_value ?? $default);
    }

    /** Lọc theo 1 nhóm của groups(). */
    public function scopeInGroup(Builder $query, string $group): void
    {
        $submitted = ShippingOrderStatus::Submitted->value;
        match (true) {
            $group === self::GROUP_SUBMITTED => $query->where('status', $submitted)->where(fn ($q) => $q->whereNull('ghn_status')->orWhere('ghn_status', '')),
            $group === self::GROUP_OTHER => $query->where('status', $submitted)->where('ghn_status', '!=', '')
                ->whereNotIn('ghn_status', array_merge(...array_values(self::GHN_GROUPS))),
            isset(self::GHN_GROUPS[$group]) => $query->where('status', $submitted)->whereIn('ghn_status', self::GHN_GROUPS[$group]),
            default => $query->where('status', $group),
        };
    }

    /** Tìm theo số điện thoại người nhận: so với các số cuối, nhập đủ số thì khớp cả số. Nhận cả +84, dấu cách. */
    public function scopePhoneMatches(Builder $query, string $phone): void
    {
        $digits = preg_replace('/\D+/', '', $phone);
        if (str_starts_with($digits, '84') && strlen($digits) >= 11) {
            $digits = '0'.substr($digits, 2);
        }
        if ($digits !== '') {
            $query->where('to_phone', 'like', '%'.$digits);
        }
    }

    /** Mã đơn a51 gửi GHN (client_order_code): gửi lại cùng mã thì GHN trả đơn cũ, không tạo trùng. */
    public function clientOrderCode(): string
    {
        return 'A51-'.$this->id;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function images(): HasMany
    {
        return $this->hasMany(ShippingOrderImage::class)->orderBy('position')->orderBy('id');
    }
}
