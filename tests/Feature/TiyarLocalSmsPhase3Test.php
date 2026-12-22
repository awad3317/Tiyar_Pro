<?php

namespace Tests\Feature;

use App\Enums\OutgoingParcelStatus;
use App\Enums\OutgoingPaymentType;
use App\Models\Office;
use App\Models\OutgoingParcel;
use App\Models\Parcel;
use App\Services\HttpSmsService;
use App\Services\ParcelArrivalNotificationService;
use Database\Seeders\FeatureSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class TiyarLocalSmsPhase3Test extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(FeatureSeeder::class);
    }

    private function createHttpsmsOffice(string $phone = '770880301'): Office
    {
        return Office::create([
            'name'                  => 'مكتب سحابي httpSMS',
            'branch_name'           => 'صنعاء',
            'whatsapp_sender_phone' => $phone,
            'httpsms_from_phone'    => '+967' . $phone,
            'httpsms_api_key'       => 'cloud-key-301',
            'sms_provider'          => 'httpsms',
            'password'              => Hash::make('password123'),
            'is_active'             => true,
        ]);
    }

    private function createTiyarLocalOffice(string $phone = '770880302', ?string $customTemplate = null): Office
    {
        return Office::create([
            'name'                     => 'مكتب تيار المحلي',
            'branch_name'              => 'عدن',
            'whatsapp_sender_phone'    => $phone,
            'httpsms_from_phone'       => '+967' . $phone,
            'httpsms_api_key'          => 'fallback-key-302',
            'sms_provider'             => 'tiyar_local',
            'sms_template'             => $customTemplate,
            'local_sms_username'       => '  sms  ',
            'local_sms_password'       => '  local-secret-302  ',
            'local_sms_sim'            => 2,
            'local_sms_webhook_secret' => 'wh-secret-phase3-12345678901234567890',
            'password'                 => Hash::make('password123'),
            'is_active'                => true,
        ]);
    }

    public function test_local_sms_config_returns_office_name_branch_trimmed_credentials_and_sms_template(): void
    {
        $customTpl = 'مرحباً {recipient}، وصل طردكم ({package}) إلى {office} - {branch}.';
        $officeWithTpl = $this->createTiyarLocalOffice('770880305', $customTpl);

        $this->actingAs($officeWithTpl, 'office')
            ->getJson(route('office.local-sms.config'))
            ->assertOk()
            ->assertJsonPath('enabled', true)
            ->assertJsonPath('username', 'sms')
            ->assertJsonPath('password', 'local-secret-302')
            ->assertJsonPath('office_name', 'مكتب تيار المحلي')
            ->assertJsonPath('branch_name', 'عدن')
            ->assertJsonPath('sms_template', $customTpl);

        // عند عدم تخصيص قالب للمكتب يُعاد القالب الافتراضي الموحد
        $officeDefaultTpl = $this->createTiyarLocalOffice('770880306', null);

        $this->actingAs($officeDefaultTpl, 'office')
            ->getJson(route('office.local-sms.config'))
            ->assertOk()
            ->assertJsonPath('enabled', true)
            ->assertJsonPath('office_name', 'مكتب تيار المحلي')
            ->assertJsonPath('sms_template', ParcelArrivalNotificationService::DEFAULT_SMS_TEMPLATE);
    }

    public function test_quick_send_single_and_store_with_already_sent_locally_save_sent_status_without_re_dispatching(): void
    {
        $localOffice = $this->createTiyarLocalOffice('770880308');

        // التأكد من عدم استدعاء HttpSmsService إطلاقاً
        $mockSms = $this->mock(HttpSmsService::class);
        $mockSms->shouldNotReceive('send');

        // 1) مسار quickSendSingle مع already_sent_locally: true
        $resSingle = $this->actingAs($localOffice, 'office')
            ->postJson(route('office.parcels.quick_send_single'), [
                'phone'                   => '781152674',
                'description'             => 'طرد عسل دوعني',
                'recipient_name'          => 'أحمد سالم',
                'channel'                 => 'sms',
                'already_sent_locally'    => true,
                'sms_provider_message_id' => 'offline-msg-001',
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('sms_sent', true);

        // منع إرجاع local_sms.required = true لعدم تكرار الإرسال بعد عودة الإنترنت
        $this->assertArrayNotHasKey('local_sms', $resSingle->json());

        $parcel1 = Parcel::findOrFail($resSingle->json('parcel.id'));
        $this->assertSame('sent', $parcel1->sms_status);
        $this->assertSame('offline-msg-001', $parcel1->sms_provider_message_id);
        $this->assertNull($parcel1->sms_failure_reason);

        // 2) مسار store القياسي مع already_sent_locally: true
        $resStore = $this->actingAs($localOffice, 'office')
            ->postJson(route('office.parcels.store'), [
                'phone'                   => '772233445',
                'description'             => 'ظرف مستندات',
                'channel'                 => 'both',
                'already_sent_locally'    => true,
                'sms_provider_message_id' => 'offline-msg-002',
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('sms_sent', true);

        $this->assertArrayNotHasKey('local_sms', $resStore->json());

        $parcel2 = Parcel::findOrFail($resStore->json('parcel.id'));
        $this->assertSame('sent', $parcel2->sms_status);
        $this->assertSame('offline-msg-002', $parcel2->sms_provider_message_id);
    }

    public function test_office_parcels_is_clean_and_whatsapp_settings_toggles_tiyar_local_sms_card(): void
    {
        $cloudOffice = $this->createHttpsmsOffice('770880311');
        $localOffice = $this->createTiyarLocalOffice('770880312');

        // 1) صفحة الطرود (/office/parcels): تحمّل السكربت في الخلفية ولا تعرض بطاقة حالة تيار SMS إطلاقاً
        $parcelsLocalRes = $this->actingAs($localOffice, 'office')
            ->get(route('office.parcels.index'))
            ->assertOk();

        $parcelsLocalRes->assertSee('js/tiyar-local-sms.js?v=5', false)
            ->assertSee('js/mursal-core.js?v=26', false)
            ->assertSee('js/outgoing-receipt-print.js?v=1', false)
            ->assertSee('hasNativeAppUpdater', false)
            ->assertSee('window.TiyarApp?.checkForUpdate?.()', false)
            ->assertSee('تحديث التطبيق')
            ->assertDontSee('ربط تقارير التسليم (Webhook)');

        // 2) صفحة إعدادات الواتساب لمكتب httpSMS: السكربت محمّل والبطاقة مخفية (enabled: false + display: none)
        $waCloudRes = $this->actingAs($cloudOffice, 'office')
            ->get(route('office.whatsapp.index'))
            ->assertOk();

        $waCloudRes->assertSee('js/tiyar-local-sms.js?v=5', false)
            ->assertSee('enabled: false', false)
            ->assertSee('style="display: none;"', false);

        // 3) صفحة إعدادات الواتساب لمكتب tiyar_local: البطاقة مفعّلة وتعرض زر ربط تقارير التسليم ورقم الشريحة
        $waLocalRes = $this->actingAs($localOffice, 'office')
            ->get(route('office.whatsapp.index'))
            ->assertOk();

        $waLocalRes->assertSee('js/tiyar-local-sms.js?v=5', false)
            ->assertSee('enabled: true', false)
            ->assertSee('simNumber: 2', false)
            ->assertSee('ربط تقارير التسليم (Webhook)');
    }

    public function test_service_worker_and_js_module_contain_v50_and_native_bridge_support(): void
    {
        $swPath = public_path('sw.js');
        $jsPath = public_path('js/tiyar-local-sms.js');
        $printJsPath = public_path('js/shipment-manifest-print.js');
        $receiptPrintJsPath = public_path('js/outgoing-receipt-print.js');

        $this->assertFileExists($swPath);
        $this->assertFileExists($jsPath);
        $this->assertFileExists($printJsPath);
        $this->assertFileExists($receiptPrintJsPath);

        $swContent = file_get_contents($swPath);
        $this->assertStringContainsString("const CACHE_NAME = 'mursal-pwa-v50';", $swContent);
        $this->assertStringContainsString("'/js/mursal-core.js?v=26'", $swContent);
        $this->assertStringContainsString("'/js/outgoing-receipt-print.js?v=1'", $swContent);
        $this->assertStringContainsString("'/js/tiyar-local-sms.js?v=5'", $swContent);
        $this->assertStringContainsString("'/js/shipment-manifest-print.js?v=25'", $swContent);
        $this->assertStringContainsString("url.pathname.startsWith('/office/local-sms')", $swContent);

        $jsContent = file_get_contents($jsPath);
        $this->assertStringContainsString('composeLocalSmsBody', $jsContent);
        $this->assertStringContainsString('sendOfflineParcelSms', $jsContent);
        $this->assertStringContainsString('/messages?limit=1', $jsContent);
        $this->assertStringContainsString('window.TiyarApp.sendSms', $jsContent);
        $this->assertStringContainsString('window.TiyarApp.getGatewayStatus', $jsContent);
        $this->assertStringContainsString('window.TiyarApp.registerWebhooks', $jsContent);

        $printJsContent = file_get_contents($printJsPath);
        $this->assertStringContainsString('window.TiyarApp.printPage', $printJsContent);
    }

    public function test_temporary_test_local_sms_route_and_view_are_removed(): void
    {
        $this->assertFileDoesNotExist(resource_path('views/test-local-sms.blade.php'));

        $office = $this->createTiyarLocalOffice('770880321');
        $this->actingAs($office, 'office')
            ->get('/test-local-sms')
            ->assertNotFound();
    }

    public function test_transit_parcel_receive_returns_local_sms_only_for_tiyar_local_offices(): void
    {
        $senderOffice = $this->createHttpsmsOffice('770880331');
        $localDestOffice = $this->createTiyarLocalOffice('770880332');
        $cloudDestOffice = $this->createHttpsmsOffice('770880333');

        $mockSms = $this->mock(HttpSmsService::class);
        $mockSms->shouldReceive('send')->once()->andReturn(['success' => true]);

        // أ) استلام طرد في مكتب tiyar_local -> لا يستدعي HttpSmsService ويعيد local_sms
        $outgoingToLocal = OutgoingParcel::create([
            'office_id'             => $senderOffice->id,
            'destination_office_id' => $localDestOffice->id,
            'sender_name'           => 'مرسل تجريبي',
            'sender_phone'          => '771111222',
            'recipient_name'        => 'مستلم محلي',
            'recipient_phone'       => '781152674',
            'package_type'          => 'كرتون أدوية',
            'receipt_number'        => '901',
            'cod_amount'            => 0,
            'payment_type'          => OutgoingPaymentType::PAID,
            'status'                => OutgoingParcelStatus::IN_TRANSIT,
            'dispatched_at'         => now(),
        ]);

        $resLocal = $this->actingAs($localDestOffice, 'office')
            ->postJson(route('office.transit-parcels.receive', $outgoingToLocal), [
                'channel' => 'sms',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('local_sms.required', true)
            ->assertJsonPath('local_sms.to', '+967781152674')
            ->assertJsonPath('local_sms.sim_number', 2);

        $this->assertNotEmpty($resLocal->json('local_sms.parcel_id'));

        // ب) استلام طرد في مكتب httpsms -> يستدعي HttpSmsService ولا يعيد local_sms
        $outgoingToCloud = OutgoingParcel::create([
            'office_id'             => $senderOffice->id,
            'destination_office_id' => $cloudDestOffice->id,
            'sender_name'           => 'مرسل تجريبي',
            'sender_phone'          => '771111222',
            'recipient_name'        => 'مستلم سحابي',
            'recipient_phone'       => '772222333',
            'package_type'          => 'طرد ملابس',
            'receipt_number'        => '902',
            'cod_amount'            => 0,
            'payment_type'          => OutgoingPaymentType::PAID,
            'status'                => OutgoingParcelStatus::IN_TRANSIT,
            'dispatched_at'         => now(),
        ]);

        $resCloud = $this->actingAs($cloudDestOffice, 'office')
            ->postJson(route('office.transit-parcels.receive', $outgoingToCloud), [
                'channel' => 'sms',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertArrayNotHasKey('local_sms', $resCloud->json());
    }
}
