<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('parcels', function (Blueprint $table) {
            if (! Schema::hasColumn('parcels', 'client_uuid')) {
                $table->uuid('client_uuid')
                    ->nullable()
                    ->unique()
                    ->after('id');
            }

            if (! Schema::hasColumn('parcels', 'photo_path')) {
                $table->string('photo_path', 255)
                    ->nullable()
                    ->after('slot_number');
            }
        });
    }

    public function down(): void
    {
        Schema::table('parcels', function (Blueprint $table) {
            if (Schema::hasColumn('parcels', 'photo_path')) {
                $table->dropColumn('photo_path');
            }

            if (Schema::hasColumn('parcels', 'client_uuid')) {
                $table->dropUnique(['client_uuid']);
                $table->dropColumn('client_uuid');
            }
        });
    }
};
