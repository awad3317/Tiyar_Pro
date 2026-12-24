<?php

namespace Database\Seeders;

use App\Models\Feature;
use App\Models\Office;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class FeatureSeeder extends Seeder
{
    public function run(): void
    {
        $featuresData = [
            [
                'code' => 'vip_customers_tab',
                'name' => 'تبويب العملاء المميزين',
                'category' => 'ui_tab',
                'description' => 'إظهار تبويب خاص بالعملاء المميزين في واجهة الطرود الخاصة بالمكتب',
            ],
            [
                'code' => 'sms_on_delivery',
                'name' => 'إرسال SMS عند تسليم الطرد',
                'category' => 'notification',
                'description' => 'إرسال رسالة نصية قصيرة (SMS) تلقائياً إلى هاتف العميل فور تغيير حالة الطرد إلى تم التسليم',
            ],
            [
                'code' => 'whatsapp_on_delivery',
                'name' => 'إرسال واتساب عند تسليم الطرد',
                'category' => 'notification',
                'description' => 'إرسال رسالة واتساب تلقائياً إلى هاتف العميل فور تغيير حالة الطرد إلى تم التسليم',
            ],
            [
                'code' => 'parcel_cod_amount',
                'name' => 'المبلغ المطلوب عند التسليم',
                'category' => 'general',
                'description' => 'إتاحة إدخال وعرض المبلغ المطلوب تحصيله من العميل عند تسليم الطرد',
            ],
            [
                'code' => 'office_accountants',
                'name' => 'نظام وتطبيق المحاسبين',
                'category' => 'general',
                'description' => 'تفعيل حسابات وتطبيق المحاسبين الخاص بالمكتب',
            ],
            [
                'code' => 'parcel_source_region',
                'name' => 'منطقة قدوم الطرد (المصدر)',
                'category' => 'general',
                'description' => 'إتاحة اختيار المنطقة القادم منها الطرد عبر قائمة قابلة للبحث في الإرسال السريع وعرضها في بطاقة الطرد ولوحة التحكم',
            ],
            [
                'code' => 'parcel_slot_number',
                'name' => 'رقم الخانة (الرف)',
                'category' => 'general',
                'description' => 'إتاحة إدخال رقم الخانة أو الرف بجانب رقم المستلم عند إضافة الطرد وعرضه في البطاقة وإدراجه كمتغير في قوالب SMS والواتساب',
            ],
            [
                'code' => 'outgoing_parcels',
                'name' => 'الطرود الصادرة',
                'category' => 'general',
                'description' => 'تفعيل قسم الطرود الصادرة لإرسال الشحنات إلى الفروع والمكاتب الأخرى ومتابعة حالتها',
            ],
            [
                'code' => 'sent_shipments',
                'name' => 'الشحنات المرسلة',
                'category' => 'general',
                'description' => 'تفعيل قسم الشحنات المرسلة لإنشاء كشوفات الشحنات بمسح الباركود وإرسالها مع السائق ومتابعة استلامها',
            ],
            [
                'code' => 'external_partner_links',
                'name' => 'روابط المكاتب الخارجية',
                'category' => 'general',
                'description' => 'تفعيل بوابة روابط المكاتب الخارجية غير المشتركة لإرسال الشحنات والطرود مباشرة إلى المكتب مع التحكم الكامل بالتفعيل وتدوير الرابط',
            ],
            [
                'code' => 'bulk_whatsapp_tab',
                'name' => 'تبويب إرسال واتساب جماعي سريع (مؤقت)',
                'category' => 'ui_tab',
                'description' => 'تبويب مؤقت لاختيار عشرات الأرقام من جهات اتصال الجوال دفعة واحدة وتسجيلها كطرود واردة مع إرسال واتساب فقط بحماية تلقائية من الحظر',
            ],
            [
                'code' => 'parcel_photo',
                'name' => 'تصوير الطرد وإرساله عبر واتساب',
                'category' => 'general',
                'description' => 'إتاحة التقاط صورة الطرد وحفظها في مجلد معزول للمكتب وإرسالها مع إشعار الواتساب للعميل مع تنظيف تلقائي',
                'default_config' => ['retention_days' => 14],
            ],
        ];

        $defaultConfigs = [];
        $features = collect();
        foreach ($featuresData as $item) {
            if (isset($item['default_config'])) {
                $defaultConfigs[$item['code']] = $item['default_config'];
            }

            $feature = Feature::query()->updateOrCreate(
                ['code' => $item['code']],
                [
                    'name' => $item['name'],
                    'category' => $item['category'],
                    'description' => $item['description'],
                ]
            );
            $features->push($feature);
        }

        $officeIds = Office::query()->pluck('id');
        if ($officeIds->isEmpty()) {
            return;
        }

        $now = now();
        $pivotRows = [];
        foreach ($officeIds as $officeId) {
            foreach ($features as $feature) {
                $defaultCfg = $defaultConfigs[$feature->code] ?? null;
                $pivotRows[] = [
                    'office_id' => $officeId,
                    'feature_id' => $feature->id,
                    'is_enabled' => false,
                    'config' => $defaultCfg !== null ? json_encode($defaultCfg, JSON_UNESCAPED_UNICODE) : null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        if (! empty($pivotRows)) {
            DB::table('office_features')->insertOrIgnore($pivotRows);
        }

        foreach ($features as $feature) {
            if (isset($defaultConfigs[$feature->code])) {
                DB::table('office_features')
                    ->where('feature_id', $feature->id)
                    ->whereNull('config')
                    ->update([
                        'config' => json_encode($defaultConfigs[$feature->code], JSON_UNESCAPED_UNICODE),
                        'updated_at' => $now,
                    ]);
            }
        }

        Office::clearAllOfficesFeaturesCache();
    }
}

