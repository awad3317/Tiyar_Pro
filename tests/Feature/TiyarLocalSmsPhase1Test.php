<?php

namespace Tests\Feature;

use App\Enums\ParcelStatus;
use App\Models\Office;
use App\Models\Parcel;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class TiyarLocalSmsPhase1Test extends TestCase
{
    use DatabaseTransactions;

    private function createDefaultOffice(string $phone = '770800101'): Office
    {
        return Office::create([
            'name'                  => 'مكتب تيار التجريبي',
            'branch_name'           => 'صنعاء',
            'whatsapp_sender_phone' => $phone,
            'httpsms_from_phone'    => '+967' . $phone,
            'httpsms_api_key'       => 'test-httpsms-key',
            'password'              => Hash::make('password123'),
            'is_active'             => true,
        ]);
    }

    private function postSignedWebhook(Office $office, array $body, string $secret, string $timestamp = '1700000000')
    {
        $rawJson = json_encode($body, JSON_UNESCAPED_UNICODE);
        $signature = hash_hmac('sha256', $rawJson . $timestamp, $secret);

        return $this->call(
            'POST',
            route('webhooks.tiyar-sms', $office),
            [],
            [],
            [],
            [
                'CONTENT_TYPE'       => 'application/json',
                'HTTP_ACCEPT'        => 'application/json',
                'HTTP_X_TIMESTAMP'   => $timestamp,
                'HTTP_X_SIGNATURE'   => $signature,
            ],
            $rawJson
        );
    }

    public function test_new_office_defaults_to_httpsms_provider(): void
    {
        $office = $this->createDefaultOffice('770800101');
        $freshOffice = $office->fresh();

        $this->assertSame('httpsms', $office->sms_provider);
        $this->assertSame('httpsms', $freshOffice->sms_provider);
        $this->assertFalse($freshOffice->usesLocalSms());
        $this->assertFalse($freshOffice->hasLocalSmsConfigured());
        $this->assertSame(1, $freshOffice->local_sms_sim);
        $this->assertNull($freshOffice->local_sms_webhook_secret);
    }

    public function test_admin_can_configure_tiyar_local_sms_without_clearing_saved_password_when_blank(): void
    {
        $admin = User::firstOrCreate(
            ['email' => 'admin-sms-test@mursal.pro'],
            ['name' => 'مسؤول الاختبار', 'password' => Hash::make('password123')]
        );

        $office = $this->createDefaultOffice('770800102');

        // 1. التحويل إلى tiyar_local مع حفظ كلمة المرور وتوليد مفتاح الـ Webhook تلقائياً
        $this->actingAs($admin, 'web')
            ->put(route('admin.offices.update', $office), [
                'name'                  => $office->name,
                'branch_name'           => $office->branch_name,
                'whatsapp_sender_phone' => $office->whatsapp_sender_phone,
                'httpsms_from_phone'    => $office->httpsms_from_phone,
                'httpsms_api_key'       => 'fallback-httpsms-key',
                'sms_provider'          => 'tiyar_local',
                'local_sms_username'    => 'sms',
                'local_sms_password'    => 'SecretPass#2026',
                'local_sms_sim'         => 2,
                'is_active'             => 1,
            ])
            ->assertRedirect();

        $office->refresh();
        $this->assertTrue($office->usesLocalSms());
        $this->assertTrue($office->hasLocalSmsConfigured());
        $this->assertSame('sms', $office->local_sms_username);
        $this->assertSame('SecretPass#2026', $office->local_sms_password);
        $this->assertSame(2, $office->local_sms_sim);
        $this->assertNotEmpty($office->local_sms_webhook_secret);
        $this->assertSame(40, strlen($office->local_sms_webhook_secret));
        $this->assertSame('fallback-httpsms-key', $office->httpsms_api_key);

        // التأكد من تخزين كلمة المرور مشفرة في قاعدة البيانات وإخفائها عند التحويل لـ JSON
        $rawEncrypted = DB::table('offices')->where('id', $office->id)->value('local_sms_password');
        $this->assertNotSame('SecretPass#2026', $rawEncrypted);
        $this->assertArrayNotHasKey('local_sms_password', $office->toArray());
        $this->assertArrayNotHasKey('local_sms_webhook_secret', $office->toArray());

        $savedSecret = $office->local_sms_webhook_secret;

        // 2. تعديل المكتب مع ترك كلمة المرور فارغة لا يمسح كلمة المرور المحفوظة
        $this->actingAs($admin, 'web')
            ->put(route('admin.offices.update', $office), [
                'name'                  => 'مكتب تيار المحدث',
                'branch_name'           => $office->branch_name,
                'whatsapp_sender_phone' => $office->whatsapp_sender_phone,
                'httpsms_from_phone'    => $office->httpsms_from_phone,
                'sms_provider'          => 'tiyar_local',
                'local_sms_username'    => 'sms',
                'local_sms_password'    => '',
                'local_sms_sim'         => 1,
                'is_active'             => 1,
            ])
            ->assertRedirect();

        $office->refresh();
        $this->assertSame('SecretPass#2026', $office->local_sms_password);
        $this->assertSame($savedSecret, $office->local_sms_webhook_secret);
        $this->assertSame(1, $office->local_sms_sim);

        // 3. صفحة التعديل تعرض رابط الـ Webhook ومفتاحه السري
        $this->actingAs($admin, 'web')
            ->get(route('admin.offices.edit', $office))
            ->assertOk()
            ->assertSee(route('webhooks.tiyar-sms', $office), false)
            ->assertSee($savedSecret, false);
    }

    public function test_webhook_rejects_invalid_signature_with_401(): void
    {
        $office = $this->createDefaultOffice('770800103');
        $office->update(['sms_provider' => 'tiyar_local']);
        $office->ensureLocalSmsWebhookSecret();

        $parcel = Parcel::create([
            'office_id'               => $office->id,
            'recipient_name'          => 'عميل اختبار التوقيع',
            'recipient_phone'         => '771234567',
            'package_type'            => 'طرد اختبار',
            'status'                  => ParcelStatus::InOffice,
            'sms_status'              => 'pending',
            'sms_provider_message_id' => 'msg-invalid-sig-1',
        ]);

        // توقيع خاطئ يُرفض بـ 401 دون تغيير حالة الطرد
        $this->postJson(route('webhooks.tiyar-sms', $office), [
            'event'   => 'sms:delivered',
            'payload' => [
                'messageId'   => 'msg-invalid-sig-1',
                'phoneNumber' => '+967771234567',
            ],
        ], [
            'X-Timestamp' => '1700000000',
            'X-Signature' => 'wrong_signature_hash_value',
        ])->assertStatus(401);

        $this->assertSame('pending', $parcel->fresh()->sms_status);
    }

    public function test_webhook_updates_parcel_by_message_id_for_sent_delivered_failed_and_prevents_downgrade(): void
    {
        $office = $this->createDefaultOffice('770800104');
        $office->update(['sms_provider' => 'tiyar_local']);
        $secret = $office->ensureLocalSmsWebhookSecret();

        $parcel = Parcel::create([
            'office_id'               => $office->id,
            'recipient_name'          => 'سالم المستلم',
            'recipient_phone'         => '772345678',
            'package_type'            => 'كرتون أدوية',
            'status'                  => ParcelStatus::InOffice,
            'sms_status'              => 'failed',
            'sms_failure_reason'      => 'فشل سابق',
            'sms_provider_message_id' => 'smsgate-msg-001',
        ]);

        // 1. حدث sms:sent يحدث الحالة إلى sent ويصفر سبب الفشل
        $this->postSignedWebhook($office, [
            'event'   => 'sms:sent',
            'payload' => [
                'messageId'   => 'smsgate-msg-001',
                'phoneNumber' => '+967772345678',
            ],
        ], $secret)
            ->assertOk()
            ->assertJson(['ok' => true, 'matched' => true, 'event' => 'sms:sent']);

        $parcel->refresh();
        $this->assertSame('sent', $parcel->sms_status);
        $this->assertNull($parcel->sms_failure_reason);

        // وضع قفل نفاد رصيد مسبقاً للتحقق من تصفيره عند sms:delivered
        Cache::put("sms_out_of_balance_office_{$office->id}", ['out_of_balance' => true], now()->addHour());
        Cache::put("sms_108_streak_office_{$office->id}", 4, now()->addHour());

        // 2. حدث sms:delivered يحدث الحالة إلى delivered ويصفر كاش نفاد الرصيد
        $this->postSignedWebhook($office, [
            'event'   => 'sms:delivered',
            'payload' => [
                'messageId'   => 'smsgate-msg-001',
                'phoneNumber' => '+967772345678',
            ],
        ], $secret)
            ->assertOk()
            ->assertJson(['ok' => true, 'matched' => true, 'event' => 'sms:delivered']);

        $parcel->refresh();
        $this->assertSame('delivered', $parcel->sms_status);
        $this->assertNull($parcel->sms_failure_reason);
        $this->assertFalse(Cache::has("sms_out_of_balance_office_{$office->id}"));
        $this->assertFalse(Cache::has("sms_108_streak_office_{$office->id}"));

        // 3. وصول حدث sms:sent متأخراً لا يخفض الحالة من delivered إلى sent
        $this->postSignedWebhook($office, [
            'event'   => 'sms:sent',
            'payload' => [
                'messageId'   => 'smsgate-msg-001',
                'phoneNumber' => '+967772345678',
            ],
        ], $secret)->assertOk();

        $this->assertSame('delivered', $parcel->fresh()->sms_status);

        // 4. حدث sms:failed لطرد آخر يضبط الحالة failed (و failed_balance عند خطأ الرصيد/108) مع سبب عربي واضح
        $failedParcel = Parcel::create([
            'office_id'               => $office->id,
            'recipient_name'          => 'خالد المستلم',
            'recipient_phone'         => '773456789',
            'package_type'            => 'طرد إلكترونيات',
            'status'                  => ParcelStatus::InOffice,
            'sms_status'              => 'pending',
            'sms_provider_message_id' => 'smsgate-msg-002',
        ]);

        $this->postSignedWebhook($office, [
            'event'   => 'sms:failed',
            'payload' => [
                'messageId'   => 'smsgate-msg-002',
                'phoneNumber' => '+967773456789',
                'reason'      => 'NO_SERVICE',
            ],
        ], $secret)->assertOk();

        $failedParcel->refresh();
        $this->assertSame('failed', $failedParcel->sms_status);
        $this->assertNotEmpty($failedParcel->sms_failure_reason);

        // فشل بسبب نفاد الرصيد (108) + اختبار الخطة البديلة عبر رقم الهاتف لطرد اليوم المعلّق
        $balanceParcel = Parcel::create([
            'office_id'       => $office->id,
            'recipient_name'  => 'ياسر المستلم',
            'recipient_phone' => '774567890',
            'package_type'    => 'ظرف مستندات',
            'status'          => ParcelStatus::InOffice,
            'sms_status'      => 'pending',
        ]);

        $this->postSignedWebhook($office, [
            'event'   => 'sms:failed',
            'payload' => [
                'messageId'   => 'smsgate-msg-003',
                'phoneNumber' => '+967774567890',
                'reason'      => 'ERROR_108_INSUFFICIENT_BALANCE',
            ],
        ], $secret)->assertOk();

        $balanceParcel->refresh();
        $this->assertSame('failed_balance', $balanceParcel->sms_status);
        $this->assertSame('smsgate-msg-003', $balanceParcel->sms_provider_message_id);
        $this->assertStringContainsString('رصيد', (string) $balanceParcel->sms_failure_reason);
        $this->assertTrue(Cache::has("sms_out_of_balance_office_{$office->id}"));
    }
}
