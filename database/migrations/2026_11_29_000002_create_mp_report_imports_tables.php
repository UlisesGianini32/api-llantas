<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('mp_report_imports')) {
            Schema::create('mp_report_imports', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('meli_account_id')->constrained('meli_accounts')->cascadeOnDelete();
                $table->string('report_type', 40)->index();
                $table->string('original_filename', 191);
                $table->string('stored_path', 255)->nullable();
                $table->string('file_sha256', 64)->index();
                $table->unsignedBigInteger('file_size_bytes')->default(0);
                $table->string('detected_encoding', 32)->nullable();
                $table->string('detected_delimiter', 8)->nullable();
                $table->string('currency_id', 8)->nullable();
                $table->date('period_from')->nullable();
                $table->date('period_to')->nullable();

                $table->string('status', 32)->default('previewed')->index();
                $table->unsignedInteger('total_rows')->default(0);
                $table->unsignedInteger('valid_rows')->default(0);
                $table->unsignedInteger('duplicate_rows')->default(0);
                $table->unsignedInteger('rejected_rows')->default(0);
                $table->unsignedInteger('matched_rows')->default(0);
                $table->unsignedInteger('unmatched_rows')->default(0);
                $table->unsignedInteger('ambiguous_rows')->default(0);
                $table->unsignedInteger('events_created')->default(0);
                $table->unsignedInteger('links_created')->default(0);

                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('confirmed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('confirmed_at')->nullable();
                $table->json('summary_meta')->nullable();
                $table->timestamps();

                $table->index(['meli_account_id', 'file_sha256'], 'mpri_account_sha_idx');
            });
        }

        if (! Schema::hasTable('mp_report_import_rows')) {
            Schema::create('mp_report_import_rows', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('mp_report_import_id')->constrained('mp_report_imports')->cascadeOnDelete();
                $table->foreignId('meli_account_id')->constrained('meli_accounts')->cascadeOnDelete();
                $table->unsignedInteger('row_number');
                $table->string('row_status', 32)->index();
                $table->string('movement_category', 48)->nullable()->index();
                $table->string('recognition_scope', 24)->default('cash_only');
                $table->string('source_id', 120)->nullable()->index();
                $table->string('external_reference', 120)->nullable();
                $table->string('order_id', 64)->nullable()->index();
                $table->foreignId('meli_order_id')->nullable()->constrained('meli_orders')->nullOnDelete();
                $table->foreignId('financial_source_event_id')->nullable()->constrained('financial_source_events')->nullOnDelete();
                $table->string('idempotency_key', 191)->nullable()->index();

                $table->bigInteger('gross_amount_cents')->nullable();
                $table->bigInteger('net_amount_cents')->nullable();
                $table->bigInteger('fee_amount_cents')->nullable();
                $table->bigInteger('shipping_amount_cents')->nullable();
                $table->bigInteger('tax_amount_cents')->nullable();
                $table->string('currency_id', 8)->nullable();
                $table->timestamp('event_date')->nullable();
                $table->string('accounting_period', 7)->nullable();
                $table->string('validation_error', 255)->nullable();
                $table->json('candidate_order_ids')->nullable();
                $table->json('payload')->nullable();
                $table->timestamps();

                $table->index(['mp_report_import_id', 'row_status'], 'mprir_import_status_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('mp_report_import_rows');
        Schema::dropIfExists('mp_report_imports');
    }
};
