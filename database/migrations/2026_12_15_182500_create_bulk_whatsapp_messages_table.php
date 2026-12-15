<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('bulk_whatsapp_messages')) {
            Schema::create('bulk_whatsapp_messages', function (Blueprint $table) {
                $table->id();
                $table->foreignId('office_id')->constrained('offices')->cascadeOnDelete();
                $table->string('recipient_phone', 20)->index();
                $table->string('status', 20)->default('pending')->index(); // pending | sent | failed | cancelled
                $table->dateTime('scheduled_at')->nullable()->index();
                $table->dateTime('sent_at')->nullable();
                $table->string('error_message', 255)->nullable();
                $table->timestamps();

                $table->index(['office_id', 'status', 'scheduled_at'], 'bulk_wa_office_status_sched_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('bulk_whatsapp_messages');
    }
};
