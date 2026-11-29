<?php

namespace Tests\Feature;

use App\Enums\OutgoingParcelStatus;
use App\Enums\OutgoingPaymentType;
use App\Models\Office;
use App\Models\OutgoingParcel;
use App\Services\HttpSmsService;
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

    private function createTiyarLocalOffice(string $phone = '770880302'): Office
    {
        return Office::create([
            'name'                     => 'مكتب تيار المحلي',
            'branch_name'              => 'عدن',
            'whatsapp_sender_phone'    => $phone,
            'httpsms_from_phone'       => '+967' . $phone,
            'httpsms_api_key'          => 'fallback-key-302',
            'sms_provider'             => 'tiyar_local',
            'local_sms_username'       => 'sms',
            'local_sms_password'       => 'local-secret-302',
            'local_sms_sim'            => 2,
            'local_sms_webhook_secret' => 'wh-secret-phase3-12345678901234567890',
            'password'                 => Hash::make('password123'),
            'is_active'                => true,
        ]);
    }

    public function test_office_parcels_view_loads_tiyar_local_sms_script_and_toggles_bar_visibility(): void
    {
        $cloudOffice = $this->createHttpsmsOffice('770880311');
        $localOffice = $this->createTiyarLocalOffice('770880312');

        // 1) مكتب httpSMS: السكربت محمّل والشريط مخفي افتراضياً (enabled: false + display: none)
        $cloudRes = $this->actingAs($cloudOffice, 'office')
            ->get(route('office.parcels.index'))
            ->assertOk();

        $cloudRes->assertSee('js/tiyar-local-sms.js?v=1', false)
            ->assertSee('enabled: false', false)
            ->assertSee('style="display: none;"', false);

        // 2) مكتب tiyar_local: الشريط مفعل ويعرض زر ربط تقارير التسليم (Webhook) ورقم الشريحة
        $localRes = $this->actingAs($localOffice, 'office')
            ->get(route('office.parcels.index'))
            ->assertOk();

        $localRes->assertSee('js/tiyar-local-sms.js?v=1', false)
            ->assertSee('enabled: true', false)
            ->assertSee('simNumber: 2', false)
            ->assertSee('ربط تقارير التسليم (Webhook)');
    }

    public function test_service_worker_and_js_module_contain_phase3_configurations(): void
    {
        $swPath = public_path('sw.js');
        $jsPath = public_path('js/tiyar-local-sms.js');

        $this->assertFileExists($swPath);
        $this->assertFileExists($jsPath);

        $swContent = file_get_contents($swPath);
        $this->assertStringContainsString("const CACHE_NAME = 'mursal-pwa-v41';", $swContent);
        $this->assertStringContainsString("'/js/tiyar-local-sms.js?v=1'", $swContent);
        $this->assertStringContainsString("url.pathname.startsWith('/office/local-sms')", $swContent);

        $jsContent = file_get_contents($jsPath);
        $this->assertStringContainsString('window.TiyarLocalSms =', $jsContent);
        $this->assertStringContainsString('syncConfig', $jsContent);
        $this->assertStringContainsString('checkHealth', $jsContent);
        $this->assertStringContainsString('dispatchLocalSms', $jsContent);
        $this->assertStringContainsString('dispatchLocalSmsQueue', $jsContent);
        $this->assertStringContainsString('registerWebhooks', $jsContent);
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
