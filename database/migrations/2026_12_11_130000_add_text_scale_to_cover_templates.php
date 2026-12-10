<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Cỡ chữ hook trên bìa (% so với cỡ gốc của bố cục, 60-160) của mẫu bìa (a90-fe note/mau-bia.txt); 100 = như trước. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cover_templates', function (Blueprint $table) {
            $table->unsignedSmallInteger('text_scale')->default(100)->after('key_color');
        });
    }

    public function down(): void
    {
        Schema::table('cover_templates', function (Blueprint $table) {
            $table->dropColumn('text_scale');
        });
    }
};
