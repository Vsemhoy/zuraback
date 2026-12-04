<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chat_groups', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('scope_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('project_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('title', 160);
            $table->text('instructions')->nullable();
            $table->json('sources')->nullable();
            $table->unsignedInteger('revision')->default(1);
            $table->boolean('is_inbox')->nullable();
            $table->unique(['scope_id', 'user_id', 'is_inbox']);
            $table->timestamps();
            $table->index(['scope_id', 'user_id']);
        });
        Schema::create('chat_topics', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('chat_group_id')->constrained()->cascadeOnDelete();
            $table->string('title', 160);
            $table->string('model');
            $table->boolean('is_archived')->default(false);
            $table->unsignedBigInteger('context_start_id')->default(0);
            $table->timestamps();
            $table->index(['chat_group_id', 'updated_at']);
        });
        Schema::create('chat_messages', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('chat_topic_id')->constrained()->cascadeOnDelete();
            $table->uuid('client_id')->nullable();
            $table->string('role', 20);
            $table->string('status', 20)->default('completed');
            $table->longText('content')->nullable();
            $table->string('error')->nullable();
            $table->json('usage')->nullable();
            $table->unsignedBigInteger('reply_to')->nullable();
            $table->timestamp('heartbeat_at')->nullable();
            $table->timestamps();
            $table->unique(['chat_topic_id', 'client_id']);
            $table->index(['chat_topic_id', 'status']);
        });
        Schema::create('chat_summaries', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('chat_topic_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('through_message_id');
            $table->text('content');
            $table->string('model');
            $table->timestamps();
            $table->index(['chat_topic_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_summaries');
        Schema::dropIfExists('chat_messages');
        Schema::dropIfExists('chat_topics');
        Schema::dropIfExists('chat_groups');
    }
};
