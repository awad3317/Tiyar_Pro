<?php

namespace Tests\Feature;

use App\Enums\ParcelStatus;
use App\Models\Feature;
use App\Models\Office;
use App\Models\Parcel;
use App\Services\HttpSmsService;
use Database\Seeders\FeatureSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class ParcelPhotoPhase1Test extends TestCase
{
    use DatabaseTransactions;

    /**
     * أصغر ملف JPEG صالح حقيقي (1x1) يمر عبر فحص finfo mimetypes:image/jpeg بدون الاعتماد على إضافة GD.
     */
    private const TINY_JPEG_BASE64 = '/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=';

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake([
            '*' => Http::response(['status' => 'ok', 'data' => ['id' => 'fake-msg']], 200),
        ]);

        (new FeatureSeeder())->run();
    }

    private function makeFakeJpeg(string $name = 'parcel.jpg'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent(
            $name,
            (string) base64_decode(self::TINY_JPEG_BASE64, true)
        );
    }

    private function makeOffice(array $overrides = []): Office
    {
        $phone = $overrides['whatsapp_sender_phone'] ?? ('77' . random_int(1000000, 9999999));

        return Office::create(array_merge([
            'name'                  => 'مكتب اختبار الصور',
            'branch_name'           => 'المكلا',
            'whatsapp_sender_phone' => $phone,
            'httpsms_from_phone'    => '+967' . $phone,
            'httpsms_api_key'       => 'test-httpsms-key',
            'password'              => Hash::make('password123'),
            'is_active'             => true,
        ], $overrides));
    }

    public function test_enabled_office_stores_photo_in_isolated_office_folder_and_returns_photo_url(): void
    {
        Storage::fake('public');

        $office = $this->makeOffice();
        $this->assertFalse($office->hasFeature('parcel_photo'));
        $this->assertSame(14, $office->getFeatureConfig('parcel_photo', 'retention_days', 14));

        $office->toggleFeature('parcel_photo', true);
        $this->assertTrue($office->hasFeature('parcel_photo'));

        $clientUuid = (string) Str::uuid();

        $res = $this->actingAs($office, 'office')
            ->post(route('office.parcels.quick_send_single'), [
                'client_uuid'    => $clientUuid,
                'phone'          => '771234567',
                'description'    => 'كرتون عسل دوعني',
                'recipient_name' => 'سالم باوزير',
                'channel'        => 'sms',
                'photo'          => $this->makeFakeJpeg('honey-box.jpg'),
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJson([
                'success' => true,
            ]);

        $parcelData = $res->json('parcel');
        $this->assertNotEmpty($parcelData['photo_path']);
        $this->assertNotEmpty($parcelData['photo_url']);

        $expectedPrefix = sprintf('parcels/office_%d/%s/', $office->id, now()->format('Y-m'));
        $this->assertStringStartsWith($expectedPrefix, $parcelData['photo_path']);
        $this->assertStringEndsWith('.jpg', $parcelData['photo_path']);

        Storage::disk('public')->assertExists($parcelData['photo_path']);
        $this->assertSame(
            Storage::disk('public')->url($parcelData['photo_path']),
            $parcelData['photo_url']
        );

        // التأكد من ظهور photo_path و photo_url في قائمة طرود المكتب (GET /office/api/parcels)
        $listRes = $this->actingAs($office, 'office')
            ->getJson(route('office.api.parcels'))
            ->assertOk();

        $matched = collect($listRes->json())->firstWhere('id', $parcelData['id']);
        $this->assertNotNull($matched);
        $this->assertSame($parcelData['photo_path'], $matched['photo_path']);
        $this->assertSame($parcelData['photo_url'], $matched['photo_url']);
    }

    public function test_disabled_office_ignores_uploaded_photo_without_failing_parcel_creation(): void
    {
        Storage::fake('public');

        $office = $this->makeOffice();
        $this->assertFalse($office->hasFeature('parcel_photo'));

        $res = $this->actingAs($office, 'office')
            ->post(route('office.parcels.quick_send_single'), [
                'phone'       => '772345678',
                'description' => 'طرد ملابس',
                'channel'     => 'sms',
                'photo'       => $this->makeFakeJpeg('clothes.jpg'),
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJson([
                'success' => true,
            ]);

        $parcelData = $res->json('parcel');
        $this->assertNull($parcelData['photo_path']);
        $this->assertNull($parcelData['photo_url']);
        $this->assertEmpty(Storage::disk('public')->allFiles('parcels'));
    }

    public function test_duplicate_client_uuid_for_same_office_is_idempotent_without_duplicating_parcel_photo_or_sms(): void
    {
        Storage::fake('public');

        $office = $this->makeOffice();
        $office->toggleFeature('parcel_photo', true);

        $mockSms = Mockery::mock(HttpSmsService::class);
        $mockSms->shouldReceive('send')
            ->once()
            ->andReturn(['success' => true]);
        $this->app->instance(HttpSmsService::class, $mockSms);

        $clientUuid = (string) Str::uuid();

        // المحاولة الأولى
        $firstRes = $this->actingAs($office, 'office')
            ->post(route('office.parcels.quick_send_single'), [
                'client_uuid' => $clientUuid,
                'phone'       => '773456789',
                'description' => 'طرد أدوية',
                'channel'     => 'sms',
                'photo'       => $this->makeFakeJpeg('first.jpg'),
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJson(['success' => true]);

        $firstParcelId = $firstRes->json('parcel.id');
        $firstPhotoPath = $firstRes->json('parcel.photo_path');

        // إعادة المزامنة بنفس client_uuid لنفس المكتب
        $secondRes = $this->actingAs($office, 'office')
            ->post(route('office.parcels.quick_send_single'), [
                'client_uuid' => $clientUuid,
                'phone'       => '773456789',
                'description' => 'طرد أدوية',
                'channel'     => 'sms',
                'photo'       => $this->makeFakeJpeg('retry.jpg'),
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJson([
                'success'    => true,
                'idempotent' => true,
            ]);

        $this->assertSame($firstParcelId, $secondRes->json('parcel.id'));
        $this->assertSame($firstPhotoPath, $secondRes->json('parcel.photo_path'));
        $this->assertSame(1, Parcel::where('office_id', $office->id)->where('client_uuid', $clientUuid)->count());
        $this->assertCount(1, Storage::disk('public')->allFiles("parcels/office_{$office->id}"));
    }

    public function test_cleanup_command_deletes_expired_and_old_delivered_photos_while_preserving_recent_ones(): void
    {
        Storage::fake('public');

        $officeDefault = $this->makeOffice(['whatsapp_sender_phone' => '774111222']);
        $officeDefault->toggleFeature('parcel_photo', true, ['retention_days' => 14]);

        $officeShort = $this->makeOffice(['whatsapp_sender_phone' => '774333444']);
        $officeShort->toggleFeature('parcel_photo', true, ['retention_days' => 7]);

        $disk = Storage::disk('public');

        // 1. طرد مسلّم مضى على updated_at أكثر من 3 أيام (يجب حذف صورته ومجلده الشهري الفارغ)
        $oldDeliveredPath = "parcels/office_{$officeDefault->id}/2026-10/old-delivered.jpg";
        $disk->put($oldDeliveredPath, 'img1');
        $oldDelivered = Parcel::create([
            'office_id'       => $officeDefault->id,
            'recipient_phone' => '771000001',
            'package_type'    => 'طرد مسلم قديم',
            'photo_path'      => $oldDeliveredPath,
            'status'          => ParcelStatus::Delivered,
            'delivered_at'    => now()->subDays(4),
        ]);
        DB::table('parcels')->where('id', $oldDelivered->id)->update([
            'created_at' => now()->subDays(5),
            'updated_at' => now()->subDays(4),
        ]);

        // 2. طرد مسلّم حديثاً قبل يوم واحد فقط (يجب الإبقاء على صورته)
        $recentDeliveredPath = "parcels/office_{$officeDefault->id}/2026-12/recent-delivered.jpg";
        $disk->put($recentDeliveredPath, 'img2');
        $recentDelivered = Parcel::create([
            'office_id'       => $officeDefault->id,
            'recipient_phone' => '771000002',
            'package_type'    => 'طرد مسلم حديث',
            'photo_path'      => $recentDeliveredPath,
            'status'          => ParcelStatus::Delivered,
            'delivered_at'    => now()->subDay(),
        ]);
        DB::table('parcels')->where('id', $recentDelivered->id)->update([
            'created_at' => now()->subDays(2),
            'updated_at' => now()->subDay(),
        ]);

        // 3. طرد لا يزال في المكتب لكن مضى على created_at أكثر من 14 يوماً (يجب حذف صورته)
        $expiredInOfficePath = "parcels/office_{$officeDefault->id}/2026-11/expired-in-office.jpg";
        $disk->put($expiredInOfficePath, 'img3');
        $expiredInOffice = Parcel::create([
            'office_id'       => $officeDefault->id,
            'recipient_phone' => '771000003',
            'package_type'    => 'طرد متأخر بالمكتب',
            'photo_path'      => $expiredInOfficePath,
            'status'          => ParcelStatus::InOffice,
        ]);
        DB::table('parcels')->where('id', $expiredInOffice->id)->update([
            'created_at' => now()->subDays(15),
            'updated_at' => now()->subDay(),
        ]);

        // 4. طرد في المكتب مضى عليه 8 أيام لمكتب مدة الاحتفاظ لديه 7 أيام (يجب حذف صورته)
        $customExpiredPath = "parcels/office_{$officeShort->id}/2026-11/custom-expired.jpg";
        $disk->put($customExpiredPath, 'img4');
        $customExpired = Parcel::create([
            'office_id'       => $officeShort->id,
            'recipient_phone' => '771000004',
            'package_type'    => 'طرد مكتب احتفاظ 7 أيام',
            'photo_path'      => $customExpiredPath,
            'status'          => ParcelStatus::InOffice,
        ]);
        DB::table('parcels')->where('id', $customExpired->id)->update([
            'created_at' => now()->subDays(8),
            'updated_at' => now()->subDays(8),
        ]);

        // 5. طرد حديث في المكتب عمره يومان (يجب الإبقاء على صورته)
        $freshInOfficePath = "parcels/office_{$officeDefault->id}/2026-12/fresh-in-office.jpg";
        $disk->put($freshInOfficePath, 'img5');
        $freshInOffice = Parcel::create([
            'office_id'       => $officeDefault->id,
            'recipient_phone' => '771000005',
            'package_type'    => 'طرد جديد بالمكتب',
            'photo_path'      => $freshInOfficePath,
            'status'          => ParcelStatus::InOffice,
        ]);
        DB::table('parcels')->where('id', $freshInOffice->id)->update([
            'created_at' => now()->subDays(2),
            'updated_at' => now()->subDays(2),
        ]);

        $this->artisan('parcels:cleanup-photos')->assertExitCode(0);

        // المنتهية تم حذف ملفاتها وتصفير photo_path ومجلداتها الشهرية الفارغة
        $disk->assertMissing($oldDeliveredPath);
        $disk->assertMissing($expiredInOfficePath);
        $disk->assertMissing($customExpiredPath);
        $this->assertNull($oldDelivered->fresh()->photo_path);
        $this->assertNull($expiredInOffice->fresh()->photo_path);
        $this->assertNull($customExpired->fresh()->photo_path);
        $this->assertFalse($disk->exists("parcels/office_{$officeDefault->id}/2026-10"));
        $this->assertFalse($disk->exists("parcels/office_{$officeDefault->id}/2026-11"));
        $this->assertFalse($disk->exists("parcels/office_{$officeShort->id}/2026-11"));

        // الحديثة بقيت سليمة 100%
        $disk->assertExists($recentDeliveredPath);
        $disk->assertExists($freshInOfficePath);
        $this->assertSame($recentDeliveredPath, $recentDelivered->fresh()->photo_path);
        $this->assertSame($freshInOfficePath, $freshInOffice->fresh()->photo_path);
    }
}
