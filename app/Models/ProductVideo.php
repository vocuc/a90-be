<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Video tài nguyên của sản phẩm: chủ shop tải lên (source shop) hoặc Google Flow tạo (source flow, làm sau). */
class ProductVideo extends Model
{
    public const SOURCE_SHOP = 'shop';

    public const SOURCE_FLOW = 'flow';

    /** Dung lượng tối đa 1 video tải lên (KB). */
    public const MAX_SIZE_KB = 204800;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['size_bytes' => 'integer', 'duration_seconds' => 'integer'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function channel(): BelongsTo
    {
        return $this->belongsTo(Channel::class);
    }
}
