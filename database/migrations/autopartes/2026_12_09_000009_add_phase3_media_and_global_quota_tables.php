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

        // P1-04: Registro estable para bloqueo atómico global de cuotas Groq entre sucursales
        $schema->create('automotive_ai_quota_locks', function (Blueprint $table): void {
            $table->id();
            $table->string('quota_scope', 80)->unique();
            $table->unsignedBigInteger('active_run_id')->nullable();
            $table->timestamp('locked_until')->nullable();
            $table->timestamp('paused_until')->nullable();
            $table->string('pause_reason', 255)->nullable();
            $table->json('last_ratelimit_headers_json')->nullable();
            $table->timestamps();
        });

        $schema->table('automotive_ai_runs', function (Blueprint $table): void {
            $table->string('quota_scope', 80)->default('groq_default_free')->after('meli_account_scope');
            $table->unsignedSmallInteger('http_attempts')->default(0)->after('http_status');
            $table->unsignedInteger('reserved_tokens')->default(0)->after('total_tokens');

            $table->index(['quota_scope', 'created_at'], 'am_ai_runs_scope_date_idx');
            $table->index(['quota_scope', 'status'], 'am_ai_runs_scope_status_idx');
        });

        // P1-02 & P1-03: Metadatos de vigencia de categoría, consulta de atributos, GTIN requerido y evidencias por campo
        $schema->table('automotive_meli_drafts', function (Blueprint $table): void {
            $table->timestamp('category_validated_at')->nullable()->after('meli_category_path');
            $table->timestamp('attributes_consulted_at')->nullable()->after('missing_attributes_json');
            $table->boolean('gtin_required')->default(false)->after('gtin_verified');
            $table->json('field_evidences_json')->nullable()->after('approved_fields_json');
            $table->json('resolved_contradictions_json')->nullable()->after('ai_contradictions_json');
        });

        // PASO 3.1, 3.6, 3.8: Extensión aditiva de automotive_meli_media_candidates para motor de fotografías
        $schema->table('automotive_meli_media_candidates', function (Blueprint $table): void {
            $table->unsignedBigInteger('meli_account_id')->nullable()->after('branch_id');
            $table->string('picture_id', 80)->nullable()->after('source_url');
            $table->string('secure_url', 1000)->nullable()->after('picture_id');
            $table->string('sha256', 64)->nullable()->after('secure_url');
            $table->unsignedInteger('width')->nullable()->after('sha256');
            $table->unsignedInteger('height')->nullable()->after('width');
            $table->unsignedInteger('size_bytes')->nullable()->after('height');
            $table->string('mime_type', 48)->nullable()->after('size_bytes');
            $table->string('shot_type', 24)->default('product')->after('mime_type'); // product, label, packaging
            $table->string('authorization_status', 24)->default('pending')->after('shot_type'); // pending, authorized, denied
            $table->string('rights_evidence', 255)->nullable()->after('authorization_status');
            $table->string('approval_status', 32)->default('pending_review')->after('review_status');
            $table->unsignedSmallInteger('sort_order')->default(0)->after('approval_status');
            $table->boolean('is_primary')->default(false)->after('sort_order');
            $table->timestamp('uploaded_at')->nullable()->after('reviewed_at');
            $table->text('last_error')->nullable()->after('uploaded_at');
            $table->json('audit_log_json')->nullable()->after('last_error');

            $table->index(['automotive_part_id', 'branch_id', 'meli_account_scope', 'approval_status'], 'am_media_part_appr_idx');
            $table->index(['automotive_part_id', 'branch_id', 'meli_account_scope', 'sha256'], 'am_media_part_sha_idx');
        });
    }

    public function down(): void
    {
        $conn = AutopartesConnectionGuard::assertSafeForSchemaChange()['connection'];
        $schema = Schema::connection($conn);

        $schema->table('automotive_meli_media_candidates', function (Blueprint $table): void {
            $table->dropIndex('am_media_part_appr_idx');
            $table->dropIndex('am_media_part_sha_idx');
            $table->dropColumn([
                'meli_account_id',
                'picture_id',
                'secure_url',
                'sha256',
                'width',
                'height',
                'size_bytes',
                'mime_type',
                'shot_type',
                'authorization_status',
                'rights_evidence',
                'approval_status',
                'sort_order',
                'is_primary',
                'uploaded_at',
                'last_error',
                'audit_log_json',
            ]);
        });

        $schema->table('automotive_meli_drafts', function (Blueprint $table): void {
            $table->dropColumn([
                'category_validated_at',
                'attributes_consulted_at',
                'gtin_required',
                'field_evidences_json',
                'resolved_contradictions_json',
            ]);
        });

        $schema->table('automotive_ai_runs', function (Blueprint $table): void {
            $table->dropIndex('am_ai_runs_scope_date_idx');
            $table->dropIndex('am_ai_runs_scope_status_idx');
            $table->dropColumn(['quota_scope', 'http_attempts', 'reserved_tokens']);
        });

        $schema->dropIfExists('automotive_ai_quota_locks');
    }
};
