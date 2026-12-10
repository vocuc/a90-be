<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Độ đậm khung chữ (%) của mẫu bìa, chỉ bố cục có khung chữ (ghep_4, hook_anh_dau); 100 = đặc như trước
 * (a90-fe note/mau-bia.txt).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cover_templates', function (Blueprint $table) {
            $table->unsignedTinyInteger('accent_opacity')->default(100)->after('accent');
        });
    }

    public function down(): void
    {
        Schema::table('cover_templates', function (Blueprint $table) {
            $table->dropColumn('accent_opacity');
        });
    }
};
