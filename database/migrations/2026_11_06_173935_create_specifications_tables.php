<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('specifications', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('scope_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('project_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignUlid('created_by')->constrained('users')->restrictOnDelete();
            $table->unsignedInteger('number');
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('visibility', 16)->default('private');
            $table->string('status', 16)->default('draft');
            $table->unsignedInteger('revision')->default(1);
            $table->unsignedInteger('next_item_number')->default(1);
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['scope_id', 'number']);
            $table->index(['scope_id', 'project_id', 'updated_at']);
        });
        Schema::create('specification_items', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('specification_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('parent_id')->nullable()->constrained('specification_items')->restrictOnDelete();
            $table->unsignedInteger('number');
            $table->unsignedInteger('sort_order')->default(0);
            $table->string('kind', 24)->default('requirement');
            $table->string('title');
            $table->longText('content')->nullable();
            $table->json('acceptance_criteria')->nullable();
            $table->foreignUlid('responsible_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('agreement_status', 24)->default('draft');
            $table->string('implementation_status', 24)->default('todo');
            $table->string('acceptance_status', 24)->default('unchecked');
            $table->text('acceptance_note')->nullable();
            $table->unsignedInteger('content_revision')->default(1);
            $table->unsignedInteger('accepted_revision')->nullable();
            $table->foreignUlid('accepted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['specification_id', 'number']);
            $table->index(['specification_id', 'parent_id', 'sort_order']);
            $table->index('responsible_id');
        });
        Schema::create('specification_revisions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('specification_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('created_by')->constrained('users')->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->json('snapshot');
            $table->char('content_hash', 64);
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['specification_id', 'version']);
        });
        Schema::create('specification_task_links', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('specification_item_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('task_id')->constrained()->restrictOnDelete();
            $table->foreignUlid('created_by')->constrained('users')->restrictOnDelete();
            $table->uuid('idempotency_key')->nullable();
            $table->char('payload_hash', 64)->nullable();
            $table->timestamps();
            $table->unique(['specification_item_id', 'task_id'], 'spec_item_task_unique');
            $table->unique(['specification_item_id', 'idempotency_key'], 'spec_item_retry_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('specification_task_links');
        Schema::dropIfExists('specification_revisions');
        Schema::dropIfExists('specification_items');
        Schema::dropIfExists('specifications');
    }
};
