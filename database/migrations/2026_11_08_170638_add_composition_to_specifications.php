<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('specifications', function (Blueprint $table) {
            $table->json('composition')->nullable();
        });
        Schema::table('specification_items', function (Blueprint $table): void {
            $table->json('blocks')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('specifications', function (Blueprint $table) {
            $table->dropColumn('composition');
        });
        Schema::table('specification_items', function (Blueprint $table): void {
            $table->dropColumn('blocks');
        });
    }
};
