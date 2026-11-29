<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('offices', function (Blueprint $table) {
            if (! Schema::hasColumn('offices', 'sms_provider')) {
                $table->string('sms_provider', 20)->default('httpsms')->after('httpsms_api_key');
            }
            if (! Schema::hasColumn('offices', 'local_sms_username')) {
                $table->string('local_sms_username', 100)->nullable()->after('sms_provider');
            }
            if (! Schema::hasColumn('offices', 'local_sms_password')) {
                $table->text('local_sms_password')->nullable()->after('local_sms_username');
            }
            if (! Schema::hasColumn('offices', 'local_sms_sim')) {
                $table->unsignedTinyInteger('local_sms_sim')->default(1)->after('local_sms_password');
            }
            if (! Schema::hasColumn('offices', 'local_sms_webhook_secret')) {
                $table->string('local_sms_webhook_secret', 64)->nullable()->after('local_sms_sim');
            }
        });

        Schema::table('parcels', function (Blueprint $table) {
            if (! Schema::hasColumn('parcels', 'sms_provider_message_id')) {
                $table->string('sms_provider_message_id', 100)
                    ->nullable()
                    ->index()
                    ->after('sms_failure_reason');
            }
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('parcels', 'sms_provider_message_id')) {
            Schema::table('parcels', function (Blueprint $table) {
                $table->dropIndex(['sms_provider_message_id']);
                $table->dropColumn('sms_provider_message_id');
            });
        }

        Schema::table('offices', function (Blueprint $table) {
            $cols = array_values(array_filter([
                'sms_provider',
                'local_sms_username',
                'local_sms_password',
                'local_sms_sim',
                'local_sms_webhook_secret',
            ], static fn (string $col) => Schema::hasColumn('offices', $col)));

            if (! empty($cols)) {
                $table->dropColumn($cols);
            }
        });
    }
};
