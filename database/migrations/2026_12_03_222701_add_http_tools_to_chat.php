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
        Schema::table('chat_groups', function (Blueprint $table) {
            $table->json('http_rules')->nullable();
        });
        Schema::create('chat_tool_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('chat_message_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_message_id')->constrained('chat_messages')->cascadeOnDelete();
            $table->string('request_key', 64)->nullable();
            $table->string('method', 8);
            $table->text('url');
            $table->string('status');
            $table->json('result')->nullable();
            $table->timestamps();
            $table->unique(['user_message_id', 'request_key']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('chat_tool_runs');
        Schema::table('chat_groups', fn (Blueprint $table) => $table->dropColumn('http_rules'));
    }
};
