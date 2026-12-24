<?php

namespace Tests\Feature;

use App\Models\Office;
use App\Services\HttpSmsService;
use Database\Seeders\FeatureSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class ParcelPhotoPhase3Test extends TestCase
{
    use DatabaseTransactions;

    private const TINY_JPEG_BASE64 = '/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=';

    protected function setUp(): void
    {
        parent::setUp();
        (new FeatureSeeder())->run();
    }

    private function makeOffice(array $overrides = []): Office
    {
        $phone = $overrides['whatsapp_sender_phone'] ?? ('77' . random_int(1000000, 9999999));

        return Office::create(array_merge([
            'name'                  => 'مكتب المرحلة الثالثة أوفلاين',
            'branch_name'           => 'القطن',
            'whatsapp_sender_phone' => $phone,
            'httpsms_from_phone'    => '+967' . $phone,
            'httpsms_api_key'       => 'test-httpsms-key',
            'password'              => Hash::make('password123'),
            'is_active'             => true,
        ], $overrides));
    }

    public function test_mursal_core_v12_unifies_streaming_and_exposes_raw_blob_store_and_formdata_sync(): void
    {
        $corePath = public_path('js/mursal-core.js');
        $parcelScriptPath = resource_path('views/office/parcels/partials/parcel-app-script.blade.php');
        $swPath = public_path('sw.js');

        $this->assertFileExists($corePath);
        $this->assertFileExists($parcelScriptPath);
        $this->assertFileExists($swPath);

        $coreJs = (string) file_get_contents($corePath);
        $this->assertStringContainsString('const DB_VERSION = 12;', $coreJs);
        $this->assertStringContainsString("parcelPhotos: 'parcel_photos'", $coreJs);
        $this->assertStringContainsString('putRaw(storeName, record)', $coreJs);
        $this->assertStringContainsString('getRaw(storeName, key)', $coreJs);
        $this->assertStringContainsString('cleanupOrphanParcelPhotos(', $coreJs);
        $this->assertStringContainsString('async buildRequestInit(', $coreJs);
        $this->assertStringContainsString("formData.append('photo', photoRecord.blob", $coreJs);

        // التأكد من إزالة التكرار من parcel-app-script.blade.php (مصدر وحيد للحقيقة في mursal-core.js)
        $parcelBladeJs = (string) file_get_contents($parcelScriptPath);
        $this->assertStringNotContainsString('addToStreamingQueue(', $parcelBladeJs);
        $this->assertStringNotContainsString('handleOfflineSingleDispatch(', $parcelBladeJs);

        // التأكد من تحديث sw.js واستثناء /storage/ من الكاش الثابت
        $swJs = (string) file_get_contents($swPath);
        $this->assertStringContainsString("const CACHE_NAME = 'mursal-pwa-v54';", $swJs);
        $this->assertStringContainsString("'/js/mursal-core.js?v=27'", $swJs);
        $this->assertStringContainsString("if (url.pathname.startsWith('/storage/')) return false;", $swJs);

        // التأكد من تحميل النسخة المحدثة في واجهات المكتب
        $office = $this->makeOffice();
        $this->actingAs($office, 'office')
            ->get(route('office.parcels.index'))
            ->assertOk()
            ->assertSee('js/mursal-core.js?v=27', false);
    }

    public function test_offline_formdata_sync_contract_with_boolean_strings_and_photo_blob_succeeds(): void
    {
        Storage::fake('public');

        $office = $this->makeOffice([
            'sms_provider'       => 'tiyar_local',
            'local_sms_username' => 'sms',
            'local_sms_password' => 'Pass1234',
        ]);
        $office->toggleFeature('parcel_photo', true);
        $office->toggleFeature('parcel_cod_amount', true);

        $mockSms = Mockery::mock(HttpSmsService::class);
        $mockSms->shouldNotReceive('send');
        $this->app->instance(HttpSmsService::class, $mockSms);

        $clientUuid = strtolower((string) Str::uuid());
        $photoBlob = UploadedFile::fake()->createWithContent(
            "{$clientUuid}.jpg",
            (string) base64_decode(self::TINY_JPEG_BASE64, true)
        );

        // محاكاة حزمة FormData التي يرسلها MursalSync.buildRequestInit عند عودة الإنترنت لطرد أُضيف أوفلاين
        $res = $this->actingAs($office, 'office')
            ->post(route('office.parcels.quick_send_single'), [
                'client_uuid'             => $clientUuid,
                'phone'                   => '771234567',
                'description'             => 'طرد أوفلاين مصور',
                'cod_amount'              => '4500',
                'channel'                 => 'both',
                'already_sent_locally'    => '1',
                'sms_provider_message_id' => 'local-msg-77',
                'photo'                   => $photoBlob,
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJson([
                'success'  => true,
                'sms_sent' => true,
            ]);

        $this->assertArrayNotHasKey('local_sms', $res->json());
        $this->assertSame($clientUuid, $res->json('parcel.client_uuid'));
        $this->assertSame('sent', $res->json('parcel.sms_status'));
        $this->assertNotEmpty($res->json('parcel.photo_path'));
        $this->assertNotEmpty($res->json('parcel.photo_url'));
        Storage::disk('public')->assertExists($res->json('parcel.photo_path'));
    }
}
