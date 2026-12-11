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

        $schema->table('automotive_meli_drafts', function (Blueprint $table): void {
            // P1-02: separación estricta proveedor documental / fabricante / marca candidata / marca verificada
            $table->string('documental_vendor', 160)->nullable()->after('commercial_brand');
            $table->string('candidate_manufacturer', 160)->nullable()->after('documental_vendor');
            $table->string('candidate_brand', 160)->nullable()->after('candidate_manufacturer');
            $table->string('verified_brand', 160)->nullable()->after('candidate_brand');
            $table->string('verified_manufacturer', 160)->nullable()->after('verified_brand');

            // P1-03: tipificación y validación estricta de código universal (GTIN)
            $table->string('gtin_type', 24)->default('none')->after('universal_code'); // none, internal_code, mpn, upc_12, ean_13, gtin_14, ean_8
            $table->boolean('gtin_verified')->default(false)->after('gtin_type');

            // P1-01 & P1-04: diferenciación ficha preparada / aprobada / publicable + estado IA + lock optimista
            $table->string('ai_status', 32)->default('pending')->after('commercial_status');
            $table->string('approval_status', 32)->default('unprepared')->after('ai_status'); // unprepared, prepared, approved, publishable
            $table->unsignedBigInteger('approved_by')->nullable()->after('approval_status');
            $table->timestamp('approved_at')->nullable()->after('approved_by');
            $table->json('approved_fields_json')->nullable()->after('approved_at');
            $table->json('missing_attributes_json')->nullable()->after('attributes_json');
            $table->json('candidate_categories_json')->nullable()->after('meli_category_path');
            $table->json('ai_contradictions_json')->nullable()->after('compatibilities_json');
            $table->json('ai_missing_info_json')->nullable()->after('ai_contradictions_json');
            $table->json('ai_sources_json')->nullable()->after('ai_missing_info_json');
            $table->json('ai_photo_queries_json')->nullable()->after('ai_sources_json');
            $table->boolean('ai_needs_human_review')->default(true)->after('ai_photo_queries_json');
            $table->unsignedInteger('draft_version')->default(1)->after('updated_by');

            $table->index(['branch_id', 'meli_account_scope', 'ai_status'], 'am_drafts_branch_scope_ai_idx');
            $table->index(['branch_id', 'meli_account_scope', 'approval_status'], 'am_drafts_branch_scope_appr_idx');
        });

        $schema->create('automotive_ai_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('automotive_part_id')->constrained('automotive_parts')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('automotive_branches')->cascadeOnDelete();
            $table->unsignedBigInteger('meli_account_scope')->default(0);
            $table->string('provider', 32);
            $table->string('model', 80);
            $table->string('prompt_version', 40);
            $table->string('input_hash', 64);
            $table->string('status', 32)->default('pending'); // pending, running, completed, cached, quota_exhausted, rate_limited, failed, blocked
            $table->boolean('cache_hit')->default(false);
            $table->unsignedInteger('prompt_tokens')->default(0);
            $table->unsignedInteger('completion_tokens')->default(0);
            $table->unsignedInteger('total_tokens')->default(0);
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->text('error_message')->nullable();
            $table->json('response_payload_json')->nullable();
            $table->unsignedBigInteger('requested_by')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['input_hash', 'provider', 'model', 'prompt_version', 'status'], 'am_ai_runs_cache_idx');
            $table->index(['branch_id', 'created_at'], 'am_ai_runs_branch_date_idx');
            $table->index(['automotive_part_id', 'branch_id', 'status'], 'am_ai_runs_part_status_idx');
        });

        $schema->create('automotive_ai_export_batches', function (Blueprint $table): void {
            $table->id();
            $table->string('batch_token', 64)->unique();
            $table->foreignId('branch_id')->constrained('automotive_branches')->cascadeOnDelete();
            $table->unsignedBigInteger('meli_account_id')->nullable();
            $table->unsignedBigInteger('meli_account_scope')->default(0);
            $table->string('contract_version', 16)->default('2.0');
            $table->json('part_ids_json');
            $table->json('part_codes_json');
            $table->json('draft_versions_json');
            $table->unsignedBigInteger('created_by');
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->index(['branch_id', 'meli_account_scope'], 'am_ai_batches_branch_scope_idx');
        });

        $schema->create('automotive_ai_proposals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('automotive_part_id')->constrained('automotive_parts')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('automotive_branches')->cascadeOnDelete();
            $table->unsignedBigInteger('meli_account_id')->nullable();
            $table->unsignedBigInteger('meli_account_scope')->default(0);
            $table->string('source_type', 24); // groq, chatgpt_import
            $table->unsignedBigInteger('ai_run_id')->nullable();
            $table->string('batch_token', 64)->nullable();
            $table->string('contract_version', 16)->default('2.0');
            $table->unsignedInteger('base_draft_version')->default(1);
            $table->string('status', 32)->default('pending_review'); // pending_review, partially_applied, applied, rejected, stale
            $table->json('payload_json');
            $table->json('diff_json')->nullable();
            $table->json('warnings_json')->nullable();
            $table->json('applied_fields_json')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->index(['automotive_part_id', 'branch_id', 'meli_account_scope', 'status'], 'am_ai_prop_part_status_idx');
            $table->index(['batch_token'], 'am_ai_prop_batch_idx');
        });

        // PASO 2.7: Candidatos de fotografías (solo metadatos y revisión; sin descargas ni subidas reales en Fase 2)
        $schema->create('automotive_meli_media_candidates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('automotive_part_id')->constrained('automotive_parts')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('automotive_branches')->cascadeOnDelete();
            $table->unsignedBigInteger('meli_account_scope')->default(0);
            $table->string('source_type', 32); // meli_catalog, manufacturer_url, chatgpt_candidate, manual_url
            $table->string('source_label', 160)->nullable();
            $table->string('source_url', 1000)->nullable();
            $table->string('identity_note', 255)->nullable();
            $table->string('review_status', 24)->default('pending'); // pending, approved_reference, rejected
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->index(['automotive_part_id', 'branch_id', 'meli_account_scope'], 'am_media_cand_part_idx');
        });
    }

    public function down(): void
    {
        $conn = AutopartesConnectionGuard::assertSafeForSchemaChange()['connection'];
        $schema = Schema::connection($conn);

        $schema->dropIfExists('automotive_meli_media_candidates');
        $schema->dropIfExists('automotive_ai_proposals');
        $schema->dropIfExists('automotive_ai_export_batches');
        $schema->dropIfExists('automotive_ai_runs');

        $schema->table('automotive_meli_drafts', function (Blueprint $table): void {
            $table->dropIndex('am_drafts_branch_scope_ai_idx');
            $table->dropIndex('am_drafts_branch_scope_appr_idx');
            $table->dropColumn([
                'documental_vendor',
                'candidate_manufacturer',
                'candidate_brand',
                'verified_brand',
                'verified_manufacturer',
                'gtin_type',
                'gtin_verified',
                'ai_status',
                'approval_status',
                'approved_by',
                'approved_at',
                'approved_fields_json',
                'missing_attributes_json',
                'candidate_categories_json',
                'ai_contradictions_json',
                'ai_missing_info_json',
                'ai_sources_json',
                'ai_photo_queries_json',
                'ai_needs_human_review',
                'draft_version',
            ]);
        });
    }
};
