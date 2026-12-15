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

    /** Mã lý do huỷ GHN nhận từ người gửi (https://developer.ghn.vn/vi/docs/order/cancel). */
    public const CANCEL_REASONS = ['GHN-CO001', 'GHN-CO002', 'GHN-CO003', 'GHN-CANCEL-OTHER'];

    /** Các trường AI có thể đánh dấu "không chắc" (FE tô vàng). */
    public const AI_FIELDS = ['to_name', 'to_phone', 'to_address', 'to_province_id', 'to_district_id', 'to_ward_code', 'cod_amount', 'note'];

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
