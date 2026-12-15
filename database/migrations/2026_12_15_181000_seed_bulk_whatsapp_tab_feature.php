<?php

use Database\Seeders\FeatureSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('features') && Schema::hasTable('office_features')) {
            (new FeatureSeeder())->run();
        }
    }

    public function down(): void
    {
        // ميزة إضافية آمنة — لا نحذف السجل في down حفاظاً على سلامة البيانات
    }
};
