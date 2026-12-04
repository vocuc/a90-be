<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Công tắc tạm dừng worker của từng tài khoản A51 (người dùng chốt 2026-12-04): chủ tài khoản tắt ở trang Quản lý worker
 * -> mọi worker không nhận việc MỚI của tài khoản (việc vẫn xếp hàng, việc đang làm vẫn trả kết quả được); bật lại chạy
 * tiếp. Việc của tài khoản khác vẫn chạy, kể cả trên worker dùng chung. null = đang chạy.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('workers_paused_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('workers_paused_at');
        });
    }
};
