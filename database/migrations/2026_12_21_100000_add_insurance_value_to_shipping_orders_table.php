<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Giá trị hàng hoá khai với GHN (insurance_value). null = người dùng chưa sửa: đơn nháp lấy theo tiền thu hộ,
 * đơn đã gửi trước khi có cột này là chưa khai (0).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipping_orders', function (Blueprint $table) {
            $table->unsignedInteger('insurance_value')->nullable()->after('cod_amount');
        });
    }

    public function down(): void
    {
        Schema::table('shipping_orders', function (Blueprint $table) {
            $table->dropColumn('insurance_value');
        });
    }
};
