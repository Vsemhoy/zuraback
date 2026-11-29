<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['ledger_income_types', 'ledger_transit_groups', 'ledger_payroll_profiles'] as $name) {
            Schema::create($name, function (Blueprint $table) use ($name) {
                $table->ulid('id')->primary();
                $table->foreignUlid('scope_id')->constrained()->restrictOnDelete();
                $table->foreignUlid('project_id')->constrained()->restrictOnDelete();
                $table->string('title');
                $table->boolean('is_archived')->default(false);
                $table->unsignedInteger('revision')->default(1);
                if ($name === 'ledger_transit_groups') {
                    $table->string('currency', 3);
                    $table->string('counterparty')->nullable();
                }
                if ($name === 'ledger_payroll_profiles') {
                    $table->json('versions');
                }
                $table->timestamps();
                $table->index(['scope_id', 'project_id']);
            });
        }
        Schema::table('ledger_transactions', function (Blueprint $table) {
            $table->foreignUlid('income_type_id')->nullable()->constrained('ledger_income_types')->restrictOnDelete();
            $table->foreignUlid('transit_group_id')->nullable()->constrained('ledger_transit_groups')->restrictOnDelete();
            $table->json('payroll_snapshot')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('ledger_transactions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('income_type_id');
            $table->dropConstrainedForeignId('transit_group_id');
            $table->dropColumn('payroll_snapshot');
        });
        Schema::dropIfExists('ledger_payroll_profiles');
        Schema::dropIfExists('ledger_transit_groups');
        Schema::dropIfExists('ledger_income_types');
    }
};
