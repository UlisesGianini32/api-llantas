<?php

use App\Support\AutopartesConnectionGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = AutopartesConnectionGuard::CONNECTION_NAME;

    public function up(): void
    {
        $conn = $this->getConnection() ?? AutopartesConnectionGuard::CONNECTION_NAME;
        AutopartesConnectionGuard::assertSafeForSchemaChange($conn);
        $schema = Schema::connection($conn);

        $schema->create('automotive_meli_drafts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('automotive_part_id')
                ->constrained('automotive_parts', 'id', 'fk_ap_meli_draft_part')
                ->restrictOnDelete();
            $table->foreignId('branch_id')
                ->constrained('automotive_branches', 'id', 'fk_ap_meli_draft_branch')
                ->restrictOnDelete();
            // Referencia lógica a meli_accounts.id en BD principal (cero FKs entre conexiones).
            $table->unsignedBigInteger('meli_account_id')->nullable()->index('ap_meli_draft_account_idx');
            // 0 = borrador base de sucursal; >0 = borrador específico de cuenta ML (unicidad estricta en MariaDB).
            $table->unsignedBigInteger('meli_account_scope')->default(0);

            $table->string('commercial_title', 120)->nullable();
            $table->string('commercial_brand', 120)->nullable();
            $table->string('commercial_mpn', 120)->nullable();
            $table->text('commercial_description')->nullable();
            $table->string('universal_code', 64)->nullable();

            $table->string('meli_category_id', 32)->nullable();
            $table->string('meli_category_name', 255)->nullable();
            $table->string('meli_category_path', 500)->nullable();

            $table->json('attributes_json')->nullable();
            $table->json('compatibilities_json')->nullable();

            // Solo metadatos/referencias (nunca binarios ni almacenamiento permanente en Plesk).
            $table->string('primary_image_url', 500)->nullable();
            $table->unsignedSmallInteger('media_count')->default(0);
            $table->string('media_status', 32)->default('pending');

            $table->string('commercial_status', 32)->default('draft');
            $table->string('publish_status', 32)->default('not_published');
            $table->string('mlm_id', 32)->nullable()->index('ap_meli_draft_mlm_idx');
            $table->string('ml_permalink', 500)->nullable();

            $table->text('last_error')->nullable();
            $table->timestamp('last_error_at')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable()->index('ap_meli_draft_updated_by_idx');
            $table->timestamps();

            $table->unique(
                ['automotive_part_id', 'branch_id', 'meli_account_scope'],
                'ap_meli_draft_part_branch_scope_unique'
            );
            $table->index(['branch_id', 'meli_account_scope', 'commercial_status'], 'ap_meli_draft_branch_comm_idx');
            $table->index(['branch_id', 'meli_account_scope', 'publish_status'], 'ap_meli_draft_branch_pub_idx');
            $table->index(['branch_id', 'meli_account_scope', 'media_status'], 'ap_meli_draft_branch_media_idx');
            $table->index(['branch_id', 'meli_account_scope', 'meli_category_id'], 'ap_meli_draft_branch_cat_idx');
        });
    }

    public function down(): void
    {
        $conn = $this->getConnection() ?? AutopartesConnectionGuard::CONNECTION_NAME;
        AutopartesConnectionGuard::assertSafeForSchemaChange($conn);
        Schema::connection($conn)->dropIfExists('automotive_meli_drafts');
    }
};
