<?php

namespace Tests\Feature;

use App\Models\Office;
use Database\Seeders\FeatureSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ParcelPhotoPhase4Test extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        (new FeatureSeeder())->run();
    }

    private function makeOffice(array $overrides = []): Office
    {
        $phone = $overrides['whatsapp_sender_phone'] ?? ('77' . random_int(1000000, 9999999));

        return Office::create(array_merge([
            'name'                  => 'مكتب المرحلة الرابعة واجهة التصوير',
            'branch_name'           => 'عدن',
            'whatsapp_sender_phone' => $phone,
            'httpsms_from_phone'    => '+967' . $phone,
            'httpsms_api_key'       => 'test-httpsms-key',
            'password'              => Hash::make('password123'),
            'is_active'             => true,
        ], $overrides));
    }

    public function test_camera_ui_and_script_render_only_for_offices_with_parcel_photo_enabled(): void
    {
        $disabledOffice = $this->makeOffice(['whatsapp_sender_phone' => '776100101']);
        $enabledOffice = $this->makeOffice(['whatsapp_sender_phone' => '776100102']);
        $enabledOffice->toggleFeature('parcel_photo', true);

        // 1. المكتب غير المفعّلة له الميزة: لا يُحمّل سكربت الكاميرا ولا تظهر أزرار التصوير أو المعرض أو مودال المعاينة
        $disabledRes = $this->actingAs($disabledOffice, 'office')
            ->get(route('office.parcels.index'))
            ->assertOk();

        $disabledRes
            ->assertSee('hasPhotoFeature: false', false)
            ->assertSee('submitQuickSmsEntry()', false)
            ->assertDontSee('js/parcel-photo-capture.js?v=1', false)
            ->assertDontSee('data-parcel-camera-toggle="true"', false)
            ->assertDontSee('data-parcel-gallery-btn="true"', false)
            ->assertDontSee('toggleInlineCamera()', false)
            ->assertDontSee('snapParcelPhoto()', false)
            ->assertDontSee('parcelCameraVideo', false)
            ->assertDontSee('photoPreviewModal.open', false);

        // 2. المكتب المفعّلة له الميزة: يظهر سكربت التصوير وأزرار الكاميرا والمعرض وشارة القائمة الحية ومودال المعاينة الخفيف
        $enabledRes = $this->actingAs($enabledOffice, 'office')
            ->get(route('office.parcels.index'))
            ->assertOk();

        $enabledRes
            ->assertSee('hasPhotoFeature: true', false)
            ->assertSee('submitQuickSmsEntry()', false)
            ->assertSee('js/parcel-photo-capture.js?v=1', false)
            ->assertSee('data-parcel-camera-toggle="true"', false)
            ->assertSee('data-parcel-gallery-btn="true"', false)
            ->assertSee('toggleInlineCamera()', false)
            ->assertSee('snapParcelPhoto()', false)
            ->assertSee('parcelCameraVideo', false)
            ->assertSee('entry.hasPhoto', false)
            ->assertSee('openPhotoPreview(p)', false)
            ->assertSee('photoPreviewModal.open', false)
            ->assertSee('تصوير الطرد');
    }

    public function test_parcel_photo_capture_script_and_service_worker_v54_precache_exist(): void
    {
        $captureJsPath = public_path('js/parcel-photo-capture.js');
        $swPath = public_path('sw.js');
        $modalPath = resource_path('views/office/parcels/partials/quick-sms-modal.blade.php');

        $this->assertFileExists($captureJsPath);
        $this->assertFileExists($swPath);

        $captureJs = (string) file_get_contents($captureJsPath);
        $this->assertStringContainsString('window.MursalParcelPhoto', $captureJs);
        $this->assertStringContainsString('compressParcelImage', $captureJs);
        $this->assertStringContainsString('maxDim = 1024', $captureJs);
        $this->assertStringContainsString('quality = 0.72', $captureJs);
        $this->assertStringContainsString('URL.revokeObjectURL', $captureJs);
        $this->assertStringContainsString('visibilitychange', $captureJs);

        $swJs = (string) file_get_contents($swPath);
        $this->assertStringContainsString("const CACHE_NAME = 'mursal-pwa-v54';", $swJs);
        $this->assertStringContainsString("'/js/parcel-photo-capture.js?v=1'", $swJs);

        // التأكد من توحيد استدعاءات addToStreamingQueue داخل submitQuickSmsEntry فقط في المودال
        $modalBlade = (string) file_get_contents($modalPath);
        $this->assertSame(1, substr_count($modalBlade, 'addToStreamingQueue('));
        $this->assertGreaterThanOrEqual(4, substr_count($modalBlade, 'submitQuickSmsEntry()'));
    }
}
