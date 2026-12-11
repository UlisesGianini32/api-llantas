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

        // Extensión aditiva de automotive_meli_drafts para formulario comercial ML y contadores de fotos separados (P1-02)
        $schema->table('automotive_meli_drafts', function (Blueprint $table): void {
            $table->decimal('channel_price_mxn', 12, 2)->nullable()->after('commercial_description');
            $table->unsignedBigInteger('channel_price_approved_by')->nullable()->after('channel_price_mxn');
            $table->timestamp('channel_price_approved_at')->nullable()->after('channel_price_approved_by');
            $table->string('listing_type_id', 32)->default('gold_special')->after('channel_price_approved_at');
            $table->string('condition', 24)->default('new')->after('listing_type_id');
            $table->string('model_name', 120)->nullable()->after('commercial_mpn');
            $table->string('warranty_text', 160)->nullable()->after('condition');
            $table->unsignedBigInteger('official_store_id')->nullable()->after('meli_account_scope');
            $table->unsignedInteger('package_weight_grams')->nullable()->after('warranty_text');
            $table->unsignedInteger('package_length_cm')->nullable()->after('package_weight_grams');
            $table->unsignedInteger('package_width_cm')->nullable()->after('package_length_cm');
            $table->unsignedInteger('package_height_cm')->nullable()->after('package_width_cm');
            $table->unsignedSmallInteger('media_candidates_count')->default(0)->after('media_count');
            $table->unsignedSmallInteger('media_approved_count')->default(0)->after('media_candidates_count');
            $table->unsignedSmallInteger('media_usable_count')->default(0)->after('media_approved_count');
        });

        // PASO 4.4 & 4.5: Publicaciones vinculadas y máquina de estados anti-duplicados (sin FKs cross-DB)
        $schema->create('automotive_meli_publications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('automotive_part_id')->constrained('automotive_parts')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('automotive_branches')->cascadeOnDelete();
            $table->unsignedBigInteger('meli_account_id');
            $table->string('seller_id', 64);
            $table->unsignedBigInteger('official_store_id')->nullable();
            $table->string('mlm_id', 64)->nullable()->unique();
            $table->string('catalog_product_id', 64)->nullable();
            $table->string('user_product_id', 64)->nullable();
            $table->string('stable_sku', 80);
            $table->string('variation_id', 64)->nullable();
            $table->decimal('published_price_mxn', 12, 2);
            $table->unsignedInteger('published_quantity')->default(0);
            $table->unsignedInteger('allocated_quota')->default(0);
            $table->string('listing_type_id', 32)->default('gold_special');
            $table->string('local_status', 32)->default('draft');
            $table->string('remote_status', 32)->nullable();
            $table->string('idempotency_key', 96)->unique();
            $table->timestamp('last_synced_at')->nullable();
            $table->text('last_error')->nullable();
            $table->json('partial_failures_json')->nullable();
            $table->json('payload_snapshot_json')->nullable();
            $table->json('audit_log_json')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();

            $table->unique(['branch_id', 'meli_account_id', 'stable_sku'], 'am_pub_branch_acct_sku_uq');
            $table->index(['automotive_part_id', 'branch_id', 'meli_account_id'], 'am_pub_part_branch_acct_idx');
            $table->index(['branch_id', 'local_status'], 'am_pub_branch_status_idx');
        });

        // PASO 4.6: Cupos exclusivos por canal/publicación sobre inventario físico HMO
        $schema->create('automotive_meli_channel_quotas', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('automotive_part_id')->constrained('automotive_parts')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('automotive_branches')->cascadeOnDelete();
            $table->unsignedBigInteger('meli_account_id');
            $table->foreignId('publication_id')->nullable()->constrained('automotive_meli_publications')->nullOnDelete();
            $table->unsignedInteger('allocated_quantity')->default(0);
            $table->unsignedInteger('order_committed_quantity')->default(0);
            $table->string('status', 24)->default('active'); // active, released, paused
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();

            $table->unique(['automotive_part_id', 'branch_id', 'meli_account_id', 'publication_id'], 'am_quota_part_branch_acct_pub_uq');
            $table->index(['branch_id', 'automotive_part_id', 'status'], 'am_quota_branch_part_status_idx');
        });

        // PASO 4.7: Pedidos Mercado Libre exclusivos de Autopartes HMO (procesamiento idempotente y aislado)
        $schema->create('automotive_meli_orders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('branch_id')->constrained('automotive_branches')->cascadeOnDelete();
            $table->unsignedBigInteger('meli_account_id');
            $table->string('seller_id', 64);
            $table->string('meli_order_id', 64);
            $table->foreignId('publication_id')->constrained('automotive_meli_publications')->cascadeOnDelete();
            $table->foreignId('automotive_part_id')->constrained('automotive_parts')->cascadeOnDelete();
            $table->string('mlm_id', 64);
            $table->string('variation_id', 64)->nullable();
            $table->unsignedInteger('quantity');
            $table->string('order_status', 40)->default('received');
            $table->boolean('reserved_from_quota')->default(false);
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('reserved_at')->nullable();
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->boolean('return_received_physically')->default(false);
            $table->boolean('return_condition_ok')->default(false);
            $table->timestamp('return_restocked_at')->nullable();
            $table->json('events_log_json')->nullable();
            $table->timestamps();

            $table->unique(['meli_account_id', 'meli_order_id'], 'am_orders_acct_meli_order_uq');
            $table->index(['branch_id', 'order_status'], 'am_orders_branch_status_idx');
        });
    }

    public function down(): void
    {
        $conn = AutopartesConnectionGuard::assertSafeForSchemaChange()['connection'];
        $schema = Schema::connection($conn);

        $schema->dropIfExists('automotive_meli_orders');
        $schema->dropIfExists('automotive_meli_channel_quotas');
        $schema->dropIfExists('automotive_meli_publications');

        $schema->table('automotive_meli_drafts', function (Blueprint $table): void {
            $table->dropColumn([
                'channel_price_mxn',
                'channel_price_approved_by',
                'channel_price_approved_at',
                'listing_type_id',
                'condition',
                'model_name',
                'warranty_text',
                'official_store_id',
                'package_weight_grams',
                'package_length_cm',
                'package_width_cm',
                'package_height_cm',
                'media_candidates_count',
                'media_approved_count',
                'media_usable_count',
            ]);
        });
    }
};
