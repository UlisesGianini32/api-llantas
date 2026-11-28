<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('inventory_dispatch_events')) {
            throw new RuntimeException(
                'La tabla inventory_dispatch_events ya existe antes de ejecutar esta migración. Se aborta en modo fail-closed para exigir revisión explícita de motor InnoDB, tipos, índices y claves foráneas.'
            );
        }

        Schema::create('inventory_dispatch_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('inventory_dispatch_id')
                ->nullable()
                ->constrained('inventory_dispatches')
                ->restrictOnDelete();
            $table->foreignId('inventory_dispatch_item_id')
                ->nullable()
                ->constrained('inventory_dispatch_items')
                ->restrictOnDelete();
            $table->foreignId('provisional_item_id')
                ->nullable()
                ->constrained('inventory_provisional_items')
                ->restrictOnDelete();
            $table->string('event_type', 48);
            $table->string('from_status', 48)->nullable();
            $table->string('to_status', 48)->nullable();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reason')->nullable();
            $table->json('payload')->nullable();
            $table->timestamp('occurred_at')->useCurrent();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['inventory_dispatch_id', 'occurred_at'], 'inv_disp_evt_disp_idx');
            $table->index(['provisional_item_id', 'occurred_at'], 'inv_disp_evt_prov_idx');
            $table->index(['event_type', 'occurred_at'], 'inv_disp_evt_type_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_dispatch_events');
    }
};
