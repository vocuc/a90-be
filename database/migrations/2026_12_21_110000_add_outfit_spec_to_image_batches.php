<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lô bìa "Chọn giày theo Gu" kiểu mới (outfit_mode = style_cover): { gu, scene, shoes: [{ product_id, name, reason, look, output_id }] }.
 * null = mọi lô khác, kể cả lô style cũ.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('image_batches', function (Blueprint $table) {
            $table->json('outfit_spec')->nullable()->after('outfit_picks');
        });
    }

    public function down(): void
    {
        Schema::table('image_batches', function (Blueprint $table) {
            $table->dropColumn('outfit_spec');
        });
    }
};
