<?php

use App\Support\AutopartesConnectionGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $conn = AutopartesConnectionGuard::assertSafeForSchemaChange()['connection'];
        $schema = Schema::connection($conn);

        // P0-01: Trazabilidad exacta de reservas ML por ubicación física (sin mezclar con otros canales)
        $schema->create('automotive_meli_quota_locations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('quota_id')->constrained('automotive_meli_channel_quotas')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('automotive_branches')->cascadeOnDelete();
            $table->foreignId('automotive_part_id')->constrained('automotive_parts')->cascadeOnDelete();
            $table->foreignId('automotive_location_id')->constrained('automotive_locations')->cascadeOnDelete();
            $table->unsignedBigInteger('meli_account_id');
            $table->foreignId('publication_id')->nullable()->constrained('automotive_meli_publications')->nullOnDelete();
            $table->unsignedInteger('allocated_quantity')->default(0);
            $table->unsignedInteger('order_committed_quantity')->default(0);
            $table->timestamps();

            $table->unique(['quota_id', 'automotive_location_id'], 'am_quota_loc_uq');
            $table->index(['branch_id', 'automotive_part_id', 'automotive_location_id'], 'am_quota_loc_part_idx');
        });

        // P1-02: Condición física verificada explícitamente (eliminar presunción automática de condition=new)
        $schema->table('automotive_meli_drafts', function (Blueprint $table): void {
            $table->boolean('condition_verified')->default(false)->after('condition');
            $table->unsignedBigInteger('condition_verified_by')->nullable()->after('condition_verified');
            $table->timestamp('condition_verified_at')->nullable()->after('condition_verified_by');
        });

        // P0-04, P1-03 & P1-06: Ventana de reconciliación y snapshot de aprobación exacta
        $schema->table('automotive_meli_publications', function (Blueprint $table): void {
            $table->unsignedSmallInteger('reconciliation_attempts')->default(0)->after('last_synced_at');
            $table->timestamp('reconciliation_window_until')->nullable()->after('reconciliation_attempts');
            $table->timestamp('reconciled_at')->nullable()->after('reconciliation_window_until');
            $table->unsignedInteger('approved_draft_version')->nullable()->after('reconciled_at');
            $table->string('approved_pictures_hash', 64)->nullable()->after('approved_draft_version');
        });

        // P1-01 & P0-03: Identidad idempotente por partida de orden + cantidades despachadas/devueltas parciales
        $schema->table('automotive_meli_orders', function (Blueprint $table): void {
            $table->string('order_item_key', 120)->default('line:0')->after('meli_order_id');
            $table->unsignedInteger('dispatched_quantity')->default(0)->after('quantity');
            $table->unsignedInteger('returned_quantity')->default(0)->after('dispatched_quantity');
            $table->string('return_case_id', 80)->nullable()->after('returned_quantity');

            $table->dropUnique('am_orders_acct_meli_order_uq');
            $table->unique(['meli_account_id', 'meli_order_id', 'order_item_key'], 'am_orders_acct_order_item_uq');
        });
    }

    public function down(): void
    {
        $conn = AutopartesConnectionGuard::assertSafeForSchemaChange()['connection'];
        $schema = Schema::connection($conn);

        $schema->table('automotive_meli_orders', function (Blueprint $table): void {
            $table->dropUnique('am_orders_acct_order_item_uq');
            $table->unique(['meli_account_id', 'meli_order_id'], 'am_orders_acct_meli_order_uq');
            $table->dropColumn(['order_item_key', 'dispatched_quantity', 'returned_quantity', 'return_case_id']);
        });

        $schema->table('automotive_meli_publications', function (Blueprint $table): void {
            $table->dropColumn([
                'reconciliation_attempts',
                'reconciliation_window_until',
                'reconciled_at',
                'approved_draft_version',
                'approved_pictures_hash',
            ]);
        });

        $schema->table('automotive_meli_drafts', function (Blueprint $table): void {
            $table->dropColumn(['condition_verified', 'condition_verified_by', 'condition_verified_at']);
        });

        $schema->dropIfExists('automotive_meli_quota_locations');
    }
};
