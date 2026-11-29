<?php

namespace Tests\Feature;

use App\Enums\ParcelStatus;
use App\Models\Office;
use App\Models\Parcel;
use App\Services\HttpSmsService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class TiyarLocalSmsPhase2Test extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake([
            '*' => Http::response(['status' => 'ok', 'data' => ['id' => 'fake-msg']], 200),
        ]);
    }

    private function makeOffice(array $overrides = []): Office
    {
        $phone = $overrides['whatsapp_sender_phone'] ?? '770900101';

        return Office::create(array_merge([
            'name'                  => 'مكتب المرحلة الثانية',
            'branch_name'           => 'عدن',
            'whatsapp_sender_phone' => $phone,
            'httpsms_from_phone'    => '+967' . $phone,
            'httpsms_api_key'       => 'cloud-httpsms-api-key',
            'password'              => Hash::make('password123'),
            'is_active'             => true,
        ], $overrides));
    }

    private function postSignedWebhook(Office $office, array $body, string $secret, string $timestamp = '1700000100')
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
                'CONTENT_TYPE'     => 'application/json',
                'HTTP_ACCEPT'      => 'application/json',
                'HTTP_X_TIMESTAMP' => $timestamp,
                'HTTP_X_SIGNATURE' => $signature,
            ],
            $rawJson
        );
    }

    public function test_httpsms_office_uses_httpsms_service_without_returning_local_sms(): void
    {
        $office = $this->makeOffice([
            'whatsapp_sender_phone' => '770900101',
            'sms_provider'          => 'httpsms',
        ]);

        $mockSms = Mockery::mock(HttpSmsService::class);
        $mockSms->shouldReceive('send')
            ->once()
            ->andReturn(['success' => true]);
        $this->app->instance(HttpSmsService::class, $mockSms);

        $res = $this->actingAs($office, 'office')
            ->postJson(route('office.parcels.quick_send_single'), [
                'phone'       => '771234567',
                'description' => 'كرتون شاي',
                'channel'     => 'sms',
            ])
            ->assertOk()
            ->assertJson([
                'success'  => true,
                'sms_sent' => true,
            ]);

        $this->assertArrayNotHasKey('local_sms', $res->json());
    }

    public function test_tiyar_local_office_skips_httpsms_and_returns_local_sms_in_quick_send_resend_and_batch(): void
    {
        $office = $this->makeOffice([
            'whatsapp_sender_phone' => '770900102',
            'sms_provider'          => 'tiyar_local',
            'local_sms_username'    => 'sms',
            'local_sms_password'    => 'LocalPass123',
            'local_sms_sim'         => 2,
        ]);

        // ضمان عدم استدعاء HttpSmsService إطلاقاً
        $mockSms = Mockery::mock(HttpSmsService::class);
        $mockSms->shouldNotReceive('send');
        $this->app->instance(HttpSmsService::class, $mockSms);

        // 1. الإرسال الفردي السريع (quickSendSingle)
        $singleRes = $this->actingAs($office, 'office')
            ->postJson(route('office.parcels.quick_send_single'), [
                'phone'       => '772345678',
                'description' => 'طرد عطور',
                'channel'     => 'sms',
            ])
            ->assertOk()
            ->assertJson([
                'success'   => true,
                'local_sms' => [
                    'required'   => true,
                    'to'         => '+967772345678',
                    'sim_number' => 2,
                ],
            ]);

        $parcelId = $singleRes->json('parcel.id');
        $parcel = Parcel::findOrFail($parcelId);
        $this->assertSame('pending', $parcel->sms_status);
        $this->assertStringContainsString('طرد عطور', (string) $singleRes->json('local_sms.message'));

        // 2. إعادة الإرسال اليدوية (resendSms)
        $parcel->update(['sms_status' => 'failed', 'sms_failure_reason' => 'خطأ سابق']);

        $this->actingAs($office, 'office')
            ->postJson(route('office.api.parcels.resend_sms', $parcel))
            ->assertOk()
            ->assertJson([
                'success'    => true,
                'sms_status' => 'pending',
                'local_sms'  => [
                    'required'   => true,
                    'parcel_id'  => $parcel->id,
                    'to'         => '+967772345678',
                    'sim_number' => 2,
                ],
            ]);

        $this->assertSame('pending', $parcel->fresh()->sms_status);

        // 3. الدفعة السريعة (quickSendSms) + تأكيد إعادة شحن الرصيد (confirmRechargeAndRetryToday)
        $batchRes = $this->actingAs($office, 'office')
            ->postJson(route('office.parcels.quick_send_sms'), [
                'channel' => 'sms',
                'items'   => [
                    ['phone' => '773111222', 'description' => 'كيس تمر'],
                    ['phone' => '774333444', 'description' => 'عسل دوعني'],
                ],
            ])
            ->assertOk()
            ->assertJson([
                'success' => true,
                'count'   => 2,
            ]);

        $queue = $batchRes->json('local_sms_queue');
        $this->assertCount(2, $queue);
        $this->assertSame('+967773111222', $queue[0]['to']);
        $this->assertSame('+967774333444', $queue[1]['to']);

        Parcel::where('id', $queue[0]['parcel_id'])->update(['sms_status' => 'failed_balance']);

        $rechargeRes = $this->actingAs($office, 'office')
            ->postJson(route('office.sms_gateway.confirm_recharge'))
            ->assertOk()
            ->assertJson([
                'success' => true,
                'count'   => 1,
            ]);

        $this->assertCount(1, $rechargeRes->json('local_sms_queue'));
        $this->assertSame($queue[0]['parcel_id'], $rechargeRes->json('local_sms_queue.0.parcel_id'));
    }

    public function test_local_sms_config_endpoint_returns_credentials_only_when_configured(): void
    {
        $cloudOffice = $this->makeOffice([
            'whatsapp_sender_phone' => '770900103',
            'sms_provider'          => 'httpsms',
        ]);

        $localOffice = $this->makeOffice([
            'whatsapp_sender_phone' => '770900104',
            'sms_provider'          => 'tiyar_local',
            'local_sms_username'    => 'sms',
            'local_sms_password'    => 'MyGateSecret99',
            'local_sms_sim'         => 1,
        ]);

        // مكتب على httpsms يستلم enabled: false فقط بدون أي أسرار
        $disabledRes = $this->actingAs($cloudOffice, 'office')
            ->getJson(route('office.local-sms.config'))
            ->assertOk()
            ->assertExactJson(['enabled' => false]);

        $this->assertArrayNotHasKey('password', $disabledRes->json());

        // مكتب مفعّل على tiyar_local يستلم كافة إعدادات الاتصال المحلي
        $this->actingAs($localOffice, 'office')
            ->getJson(route('office.local-sms.config'))
            ->assertOk()
            ->assertJson([
                'enabled'            => true,
                'sms_provider'       => 'tiyar_local',
                'url'                => 'http://127.0.0.1:8080',
                'username'           => 'sms',
                'password'           => 'MyGateSecret99',
                'sim_number'         => 1,
                'webhook_url'        => route('webhooks.tiyar-sms', $localOffice->id),
                'has_cloud_fallback' => true,
            ]);

        $this->assertNotEmpty($localOffice->fresh()->local_sms_webhook_secret);
    }

    public function test_local_sms_result_endpoint_saves_message_id_respects_delivered_and_triggers_cloud_fallback(): void
    {
        $office = $this->makeOffice([
            'whatsapp_sender_phone' => '770900105',
            'sms_provider'          => 'tiyar_local',
            'local_sms_username'    => 'sms',
            'local_sms_password'    => 'LocalPass99',
        ]);

        $p1 = Parcel::create([
            'office_id'       => $office->id,
            'recipient_name'  => 'مازن',
            'recipient_phone' => '775111222',
            'package_type'    => 'طرد كتب',
            'status'          => ParcelStatus::InOffice,
            'sms_status'      => 'pending',
        ]);

        // 1. حفظ provider_message_id وتحديث الحالة إلى sent
        $this->actingAs($office, 'office')
            ->postJson(route('office.parcels.local-sms-result', $p1), [
                'status'              => 'sent',
                'provider_message_id' => 'local-msg-700',
            ])
            ->assertOk()
            ->assertJson([
                'success'       => true,
                'fallback_used' => false,
                'sms_status'    => 'sent',
            ]);

        $p1->refresh();
        $this->assertSame('local-msg-700', $p1->sms_provider_message_id);
        $this->assertSame('sent', $p1->sms_status);

        // 2. إذا سبق الـ Webhook وحدّث الطرد إلى delivered، لا يخفضها local-sms-result إلى sent
        $p1->update(['sms_status' => 'delivered']);

        $this->actingAs($office, 'office')
            ->postJson(route('office.parcels.local-sms-result', $p1), [
                'status'              => 'sent',
                'provider_message_id' => 'local-msg-700',
            ])
            ->assertOk()
            ->assertJson(['sms_status' => 'delivered']);

        $this->assertSame('delivered', $p1->fresh()->sms_status);

        // 3. عند local_failed + fallback_to_cloud: true يُشغّل HttpSmsService تلقائياً
        $p2 = Parcel::create([
            'office_id'       => $office->id,
            'recipient_name'  => 'فؤاد',
            'recipient_phone' => '776333444',
            'package_type'    => 'قطع إلكترونية',
            'status'          => ParcelStatus::InOffice,
            'sms_status'      => 'pending',
        ]);

        $mockSms = Mockery::mock(HttpSmsService::class);
        $mockSms->shouldReceive('send')
            ->once()
            ->withArgs(fn ($to, $msg, $key, $from) => $to === '776333444' && str_contains($msg, 'قطع إلكترونية') && $key === 'cloud-httpsms-api-key')
            ->andReturn(['success' => true]);
        $this->app->instance(HttpSmsService::class, $mockSms);

        $this->actingAs($office, 'office')
            ->postJson(route('office.parcels.local-sms-result', $p2), [
                'status'            => 'local_failed',
                'fallback_to_cloud' => true,
                'error'             => 'TypeError: Failed to fetch',
            ])
            ->assertOk()
            ->assertJson([
                'success'       => true,
                'fallback_used' => true,
                'sms_status'    => 'pending',
            ]);

        // 4. عند local_failed بدون fallback_to_cloud يسجل سبب فشل عربي واضح
        $p3 = Parcel::create([
            'office_id'       => $office->id,
            'recipient_name'  => 'نبيل',
            'recipient_phone' => '777555666',
            'package_type'    => 'ملابس',
            'status'          => ParcelStatus::InOffice,
            'sms_status'      => 'pending',
        ]);

        $this->actingAs($office, 'office')
            ->postJson(route('office.parcels.local-sms-result', $p3), [
                'status'            => 'local_failed',
                'fallback_to_cloud' => false,
            ])
            ->assertOk()
            ->assertJson([
                'success'       => true,
                'fallback_used' => false,
                'sms_status'    => 'failed',
            ]);

        $this->assertStringContainsString('تطبيق تيار SMS غير مشغّل', (string) $p3->fresh()->sms_failure_reason);
    }

    public function test_webhook_supports_payload_recipient_fallback_and_sms_cancelled_event(): void
    {
        $office = $this->makeOffice([
            'whatsapp_sender_phone' => '770900106',
            'sms_provider'          => 'tiyar_local',
        ]);
        $secret = $office->ensureLocalSmsWebhookSecret();

        $parcel = Parcel::create([
            'office_id'       => $office->id,
            'recipient_name'  => 'عميل الإلغاء',
            'recipient_phone' => '778999000',
            'package_type'    => 'طرد اختبار الإلغاء',
            'status'          => ParcelStatus::InOffice,
            'sms_status'      => 'pending',
        ]);

        $this->postSignedWebhook($office, [
            'event'   => 'sms:cancelled',
            'payload' => [
                'messageId' => 'cancelled-msg-55',
                'recipient' => '+967778999000',
            ],
        ], $secret)
            ->assertOk()
            ->assertJson([
                'ok'      => true,
                'matched' => true,
                'event'   => 'sms:cancelled',
            ]);

        $parcel->refresh();
        $this->assertSame('failed', $parcel->sms_status);
        $this->assertSame('cancelled-msg-55', $parcel->sms_provider_message_id);
        $this->assertStringContainsString('تم إلغاء إرسال الرسالة من تطبيق تيار SMS', (string) $parcel->sms_failure_reason);
    }
}
