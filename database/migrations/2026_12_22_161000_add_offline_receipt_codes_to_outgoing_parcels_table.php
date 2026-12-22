<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('outgoing_parcels', function (Blueprint $table) {
            if (! Schema::hasColumn('outgoing_parcels', 'client_uuid')) {
                $table->uuid('client_uuid')
                    ->nullable()
                    ->unique()
                    ->after('id');
            }

            if (! Schema::hasColumn('outgoing_parcels', 'global_receipt_code')) {
                $table->string('global_receipt_code', 64)
                    ->nullable()
                    ->unique()
                    ->after('receipt_number');
            }

            if (! Schema::hasColumn('outgoing_parcels', 'offline_printed_number')) {
                $table->unsignedBigInteger('offline_printed_number')
                    ->nullable()
                    ->after('global_receipt_code');
            }
        });

        // تعبئة آمنة للسجلات القائمة دون المساس بالأرقام التسلسلية المعروضة
        DB::table('outgoing_parcels')
            ->whereNotNull('office_id')
            ->whereNull('global_receipt_code')
            ->update([
                'global_receipt_code' => DB::raw("LEFT(CONCAT('O', office_id, '-', COALESCE(NULLIF(receipt_number, ''), LEFT(id, 8))), 64)"),
            ]);

        DB::table('outgoing_parcels')
            ->whereNull('office_id')
            ->whereNull('global_receipt_code')
            ->update([
                'global_receipt_code' => DB::raw("LEFT(CONCAT('EXT-', COALESCE(external_partner_link_id, 0), '-', COALESCE(NULLIF(receipt_number, ''), '0'), '-', LEFT(id, 8)), 64)"),
            ]);

        // إضافة فهرس فريد مركّب على (office_id, receipt_number) إن لم يكن موجوداً مسبقاً
        // (يسمح MySQL بتعدد صفوف NULL في office_id لطرود المكاتب الخارجية بدون أي تعارض)
        $hasCompositeUnique = false;
        foreach (Schema::getIndexes('outgoing_parcels') as $index) {
            $cols = $index['columns'] ?? [];
            if (($index['unique'] ?? false) && $cols === ['office_id', 'receipt_number']) {
                $hasCompositeUnique = true;
                break;
            }
        }

        if (! $hasCompositeUnique) {
            Schema::table('outgoing_parcels', function (Blueprint $table) {
                $table->unique(['office_id', 'receipt_number'], 'outgoing_parcels_office_receipt_unique');
            });
        }
    }

    public function down(): void
    {
        $hasCompositeUnique = false;
        foreach (Schema::getIndexes('outgoing_parcels') as $index) {
            if (($index['name'] ?? '') === 'outgoing_parcels_office_receipt_unique') {
                $hasCompositeUnique = true;
                break;
            }
        }

        Schema::table('outgoing_parcels', function (Blueprint $table) use ($hasCompositeUnique) {
            if ($hasCompositeUnique) {
                $table->dropUnique('outgoing_parcels_office_receipt_unique');
            }
            if (Schema::hasColumn('outgoing_parcels', 'offline_printed_number')) {
                $table->dropColumn('offline_printed_number');
            }
            if (Schema::hasColumn('outgoing_parcels', 'global_receipt_code')) {
                $table->dropUnique(['global_receipt_code']);
                $table->dropColumn('global_receipt_code');
            }
            if (Schema::hasColumn('outgoing_parcels', 'client_uuid')) {
                $table->dropUnique(['client_uuid']);
                $table->dropColumn('client_uuid');
            }
        });
    }
};
