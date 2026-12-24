<?php

namespace Tests\Feature;

use App\Enums\ParcelStatus;
use App\Models\Office;
use App\Models\Parcel;
use App\Services\WhatsAppQueueScheduler;
use Database\Seeders\FeatureSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ParcelPhotoPhase2Test extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        (new FeatureSeeder())->run();

        // ضمان عدم معالجة طرود قديمة مستحقة من بيانات أخرى أثناء تشغيل whatsapp:process-queue داخل الاختبار
        Parcel::query()
            ->where('whatsapp_status', 'pending')
            ->where('whatsapp_scheduled_at', '<=', now())
            ->update(['whatsapp_scheduled_at' => now()->addHours(2)]);
    }

    private function makeWhatsAppOffice(array $overrides = []): Office
    {
        $phone = $overrides['whatsapp_sender_phone'] ?? ('77' . random_int(1000000, 9999999));

        $office = Office::create(array_merge([
            'name'                  => 'مكتب واتساب الصور',
            'branch_name'           => 'سيئون',
            'whatsapp_sender_phone' => $phone,
            'httpsms_from_phone'    => '+967' . $phone,
            'httpsms_api_key'       => 'test-httpsms-key',
            'whatsapp_base_url'     => 'http://evolution-test.local:4000',
            'whatsapp_api_key'      => 'evo-test-token',
            'password'              => Hash::make('password123'),
            'is_active'             => true,
        ], $overrides));

        Cache::forget(WhatsAppQueueScheduler::statusCacheKey($office->id));

        return $office;
    }

    public function test_queue_sends_media_with_image_caption_and_delay_when_feature_enabled_and_photo_exists(): void
    {
        Storage::fake('public');

        Http::fake([
            'http://evolution-test.local:4000/instance/status' => Http::response([
                'data' => ['Connected' => true, 'LoggedIn' => true],
            ], 200),
            'http://evolution-test.local:4000/send/media' => Http::response([
                'status' => 'sent',
            ], 200),
            'http://evolution-test.local:4000/send/text' => Http::response([
                'status' => 'sent',
            ], 200),
        ]);

        $office = $this->makeWhatsAppOffice();
        $office->toggleFeature('parcel_photo', true);

        $photoPath = "parcels/office_{$office->id}/2026-12/sample-box.jpg";
        Storage::disk('public')->put($photoPath, 'fake-jpeg-bytes');

        $parcel = Parcel::create([
            'office_id'             => $office->id,
            'recipient_name'        => 'عبدالله الكندي',
            'recipient_phone'       => '771234567',
            'package_type'          => 'كرتون قطع غيار',
            'photo_path'            => $photoPath,
            'status'                => ParcelStatus::InOffice,
            'whatsapp_status'       => 'pending',
            'whatsapp_scheduled_at' => now()->subMinute(),
        ]);

        $this->artisan('whatsapp:process-queue')->assertExitCode(0);

        $this->assertSame('sent', $parcel->fresh()->whatsapp_status);
        $this->assertNotNull($parcel->fresh()->whatsapp_sent_at);

        Http::assertSent(function (HttpClientRequest $request) use ($photoPath) {
            if (! str_ends_with($request->url(), '/send/media')) {
                return false;
            }
            $data = $request->data();
            $cleanCaption = preg_replace('/[\x{200B}-\x{200D}\x{FEFF}]/u', '', (string) ($data['caption'] ?? ''));

            return ($data['number'] ?? null) === '967771234567'
                && ($data['type'] ?? null) === 'image'
                && ($data['url'] ?? null) === Storage::disk('public')->url($photoPath)
                && ! empty($cleanCaption)
                && str_contains($cleanCaption, 'كرتون قطع غيار')
                && isset($data['delay'])
                && is_int($data['delay']);
        });

        Http::assertNotSent(fn (HttpClientRequest $req) => str_ends_with($req->url(), '/send/text'));
    }

    public function test_falls_back_to_send_text_when_photo_file_is_missing_from_disk(): void
    {
        Storage::fake('public');

        Http::fake([
            'http://evolution-test.local:4000/instance/status' => Http::response([
                'data' => ['Connected' => true, 'LoggedIn' => true],
            ], 200),
            'http://evolution-test.local:4000/send/media' => Http::response(['status' => 'sent'], 200),
            'http://evolution-test.local:4000/send/text'  => Http::response(['status' => 'sent'], 200),
        ]);

        $office = $this->makeWhatsAppOffice();
        $office->toggleFeature('parcel_photo', true);

        // الملف غير موجود فعلياً على قرص public
        $parcel = Parcel::create([
            'office_id'             => $office->id,
            'recipient_phone'       => '772345678',
            'package_type'          => 'طرد إلكترونيات',
            'photo_path'            => "parcels/office_{$office->id}/2026-12/deleted-photo.jpg",
            'status'                => ParcelStatus::InOffice,
            'whatsapp_status'       => 'pending',
            'whatsapp_scheduled_at' => now()->subMinute(),
        ]);

        $this->artisan('whatsapp:process-queue')->assertExitCode(0);

        $this->assertSame('sent', $parcel->fresh()->whatsapp_status);
        Http::assertNotSent(fn (HttpClientRequest $req) => str_ends_with($req->url(), '/send/media'));
        Http::assertSent(function (HttpClientRequest $req) {
            $cleanText = preg_replace('/[\x{200B}-\x{200D}\x{FEFF}]/u', '', (string) ($req['text'] ?? ''));

            return str_ends_with($req->url(), '/send/text')
                && ($req['number'] ?? null) === '967772345678'
                && str_contains($cleanText, 'طرد إلكترونيات');
        });
    }

    public function test_falls_back_to_send_text_when_send_media_fails_with_non_disconnect_error(): void
    {
        Storage::fake('public');

        Http::fake([
            'http://evolution-test.local:4000/instance/status' => Http::response([
                'data' => ['Connected' => true, 'LoggedIn' => true],
            ], 200),
            'http://evolution-test.local:4000/send/media' => Http::response([
                'error'   => 'failed to download media from remote url',
                'message' => 'failed to download media from remote url',
            ], 400),
            'http://evolution-test.local:4000/send/text' => Http::response([
                'status' => 'sent',
            ], 200),
        ]);

        $office = $this->makeWhatsAppOffice();
        $office->toggleFeature('parcel_photo', true);

        $photoPath = "parcels/office_{$office->id}/2026-12/unreachable-photo.jpg";
        Storage::disk('public')->put($photoPath, 'fake-jpeg-bytes');

        $parcel = Parcel::create([
            'office_id'             => $office->id,
            'recipient_phone'       => '773456789',
            'package_type'          => 'حقيبة مستندات',
            'photo_path'            => $photoPath,
            'status'                => ParcelStatus::InOffice,
            'whatsapp_status'       => 'pending',
            'whatsapp_scheduled_at' => now()->subMinute(),
        ]);

        // تجربة من خلال resendWhatsapp أيضاً للتأكد من عمل المساعد المشترك في المسارين
        $this->actingAs($office, 'office')
            ->postJson(route('office.api.parcels.resend_whatsapp', $parcel))
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertSame('sent', $parcel->fresh()->whatsapp_status);
        Http::assertSent(fn (HttpClientRequest $req) => str_ends_with($req->url(), '/send/media'));
        Http::assertSent(fn (HttpClientRequest $req) => str_ends_with($req->url(), '/send/text'));
    }

    public function test_does_not_fall_back_to_send_text_when_send_media_fails_with_disconnect_error(): void
    {
        Storage::fake('public');

        Http::fake([
            'http://evolution-test.local:4000/instance/status' => Http::response([
                'data' => ['Connected' => true, 'LoggedIn' => true],
            ], 200),
            'http://evolution-test.local:4000/send/media' => Http::response([
                'message' => 'Whatsapp session disconnected / not logged in',
            ], 500),
            'http://evolution-test.local:4000/send/text' => Http::response([
                'status' => 'sent',
            ], 200),
        ]);

        $office = $this->makeWhatsAppOffice();
        $office->toggleFeature('parcel_photo', true);

        $photoPath = "parcels/office_{$office->id}/2026-12/disc-photo.jpg";
        Storage::disk('public')->put($photoPath, 'fake-jpeg-bytes');

        $parcel = Parcel::create([
            'office_id'             => $office->id,
            'recipient_phone'       => '774567890',
            'package_type'          => 'طرد عسل',
            'photo_path'            => $photoPath,
            'status'                => ParcelStatus::InOffice,
            'whatsapp_status'       => 'pending',
            'whatsapp_scheduled_at' => now()->subMinute(),
        ]);

        $this->artisan('whatsapp:process-queue')->assertExitCode(0);

        Http::assertSent(fn (HttpClientRequest $req) => str_ends_with($req->url(), '/send/media'));
        Http::assertNotSent(fn (HttpClientRequest $req) => str_ends_with($req->url(), '/send/text'));
        $this->assertSame('offline', Cache::get(WhatsAppQueueScheduler::statusCacheKey($office->id)));
    }

    public function test_sends_text_directly_when_parcel_photo_feature_is_disabled_and_scheduler_adds_photo_delay(): void
    {
        Storage::fake('public');

        Http::fake([
            'http://evolution-test.local:4000/instance/status' => Http::response([
                'data' => ['Connected' => true, 'LoggedIn' => true],
            ], 200),
            'http://evolution-test.local:4000/send/media' => Http::response(['status' => 'sent'], 200),
            'http://evolution-test.local:4000/send/text'  => Http::response(['status' => 'sent'], 200),
        ]);

        $office = $this->makeWhatsAppOffice();
        $this->assertFalse($office->hasFeature('parcel_photo'));

        $photoPath = "parcels/office_{$office->id}/2026-12/disabled-office.jpg";
        Storage::disk('public')->put($photoPath, 'fake-jpeg-bytes');

        $parcel = Parcel::create([
            'office_id'       => $office->id,
            'recipient_phone' => '775678901',
            'package_type'    => 'طرد كتب',
            'photo_path'      => $photoPath,
            'status'          => ParcelStatus::InOffice,
        ]);

        // التحقق من إضافة تأخير الصورة (+10 إلى +15 ثانية فوق FIRST_MIN=20..45 => على الأقل 30 ثانية)
        $schedule = app(WhatsAppQueueScheduler::class)->scheduleForParcel($parcel, $office, true);
        $this->assertTrue($schedule['queued']);
        $diffSeconds = now()->diffInSeconds($schedule['scheduled_at'], false);
        $this->assertGreaterThanOrEqual(29, $diffSeconds);
        $this->assertLessThanOrEqual(62, $diffSeconds);

        // تقديم موعد الطرد لمعالجته الآن والتأكد من إرسال sendText مباشرة دون sendMedia لأن الميزة مغلقة
        $parcel->forceFill(['whatsapp_scheduled_at' => now()->subMinute()])->save();

        $this->artisan('whatsapp:process-queue')->assertExitCode(0);

        $this->assertSame('sent', $parcel->fresh()->whatsapp_status);
        Http::assertNotSent(fn (HttpClientRequest $req) => str_ends_with($req->url(), '/send/media'));
        Http::assertSent(fn (HttpClientRequest $req) => str_ends_with($req->url(), '/send/text'));
    }
}
