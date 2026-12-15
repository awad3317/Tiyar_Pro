<?php

namespace Tests\Feature;

use App\Models\BulkWhatsAppMessage;
use App\Models\Office;
use App\Models\Parcel;
use App\Services\HttpSmsService;
use App\Services\WhatsAppMessageComposer;
use Carbon\Carbon;
use Database\Seeders\FeatureSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BulkWhatsAppTabTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(FeatureSeeder::class);
    }

    private function createOffice(string $phone = '770990101', bool $enableBulkTab = false): Office
    {
        $office = Office::create([
            'name'                   => 'مكتب الزاجل للنقل الدولي',
            'branch_name'            => 'القطن',
            'whatsapp_sender_phone'  => $phone,
            'whatsapp_base_url'      => 'https://wa.example.test',
            'whatsapp_api_key'       => 'wa-test-key-123',
            'whatsapp_instance_name' => 'office_zajel_inst',
            'httpsms_from_phone'     => '+967' . $phone,
            'httpsms_api_key'        => 'sms-test-key-123',
            'password'               => Hash::make('password123'),
            'is_active'              => true,
        ]);

        Cache::put('whatsapp_status_office_' . $office->id, 'online', now()->addMinutes(15));

        if ($enableBulkTab) {
            $office->syncFeaturesStatus(['bulk_whatsapp_tab']);
            $office->refreshFeaturesCache();
        } else {
            $office->syncFeaturesStatus([]);
            $office->refreshFeaturesCache();
        }

        return $office;
    }

    public function test_bulk_whatsapp_tab_is_hidden_and_blocked_when_feature_is_disabled(): void
    {
        $office = $this->createOffice('770990111', false);

        $this->actingAs($office, 'office')
            ->get(route('office.parcels.index'))
            ->assertOk()
            ->assertDontSee('data-nav-label="واتساب جماعي"', false);

        $resGet = $this->actingAs($office, 'office')
            ->get(route('office.bulk_whatsapp.index'));
        $this->assertTrue(in_array($resGet->getStatusCode(), [302, 403], true));

        $resPost = $this->actingAs($office, 'office')
            ->postJson(route('office.bulk_whatsapp.send'), [
                'phones' => ['771234567'],
            ]);
        $this->assertTrue(in_array($resPost->getStatusCode(), [302, 403], true));
    }

    public function test_schedules_100_campaign_numbers_without_polluting_parcels_and_prevents_duplicates_and_dispatches_polymorphic_message(): void
    {
        $office = $this->createOffice('770990122', true);

        $mockSms = $this->mock(HttpSmsService::class);
        $mockSms->shouldNotReceive('send');

        $this->actingAs($office, 'office')
            ->get(route('office.bulk_whatsapp.index'))
            ->assertOk()
            ->assertSee('اختيار الأرقام من جهات اتصال الجوال')
            ->assertSee('رحلة الزاجل رقم 2');

        $phones = [];
        for ($i = 0; $i < 100; $i++) {
            $base = '77' . str_pad((string) (1000000 + $i), 7, '0', STR_PAD_LEFT);
            $phones[] = ($i % 2 === 0) ? ('+967 ' . $base) : ('0' . $base);
        }
        $phones[] = '771000000'; // مكرر داخل نفس الدفعة
        $phones[] = '+966501234567'; // غير يمني

        $parcelsBefore = Parcel::where('office_id', $office->id)->count();

        $res = $this->actingAs($office, 'office')
            ->postJson(route('office.bulk_whatsapp.send'), [
                'phones' => $phones,
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('queued_count', 100)
            ->assertJsonPath('skipped_duplicates', 0);

        // عدم إنشاء أي طرود وهمية في جدول الطرود
        $this->assertSame($parcelsBefore, Parcel::where('office_id', $office->id)->count());

        $queuedItems = BulkWhatsAppMessage::where('office_id', $office->id)
            ->orderBy('scheduled_at')
            ->get();

        $this->assertCount(100, $queuedItems);

        // التحقق من فواصل الحماية من الحظر (>= 80 ثانية + استراحات بشرية طويلة كل 12 رسالة)
        $prevTime = null;
        $humanBreaksDetected = 0;
        foreach ($queuedItems as $idx => $item) {
            $currTime = Carbon::parse($item->scheduled_at);
            if ($prevTime !== null) {
                $gapSeconds = $prevTime->diffInSeconds($currTime, false);
                $this->assertGreaterThanOrEqual(80, $gapSeconds, "Gap at index {$idx} must be >= 80s");
                if ($gapSeconds >= 620) {
                    $humanBreaksDetected++;
                }
            }
            $prevTime = $currTime;
        }
        $this->assertGreaterThanOrEqual(8, $humanBreaksDetected);

        // التحقق من درع منع التكرار عبر الدفعات (إذا أعاد اختيار 2 مضافين مسبقاً + 1 جديد)
        $resBatch2 = $this->actingAs($office, 'office')
            ->postJson(route('office.bulk_whatsapp.send'), [
                'phones' => ['771000000', '771000001', '781555666'],
            ])
            ->assertOk()
            ->assertJsonPath('queued_count', 1)
            ->assertJsonPath('skipped_duplicates', 2);

        // التحقق من أن مولّد رسالة الزاجل ينتج نصوصاً مختلفة الهاش مع الحفاظ على الأرقام الأربعة والتفاصيل كاملة
        $composer = app(WhatsAppMessageComposer::class);
        $v1 = $composer->composeFixedCampaignVariant();
        $v2 = $composer->composeFixedCampaignVariant();

        $this->assertNotSame($v1, $v2);
        foreach (['773136727', '781989021', '772038561', '782154133', '(2)', '2026'] as $mustContain) {
            $this->assertStringContainsString($mustContain, $v1);
            $this->assertStringContainsString($mustContain, $v2);
        }

        // محاكاة حلول موعد أول رسالة وتشغيل أمر الطابور whatsapp:process-queue
        Http::fake([
            '*' => Http::response(['status' => 'success', 'messageId' => 'wa-msg-1'], 200),
        ]);

        $firstItem = $queuedItems->first();
        $firstItem->update(['scheduled_at' => now()->subSeconds(5)]);

        $this->artisan('whatsapp:process-queue')->assertSuccessful();

        $this->assertSame('sent', $firstItem->fresh()->status);
        $this->assertNotNull($firstItem->fresh()->sent_at);
        // التأكد أنه أرسل رسالة واحدة فقط في هذه الدقيقة وأبقى الباقي pending
        $this->assertSame(100, BulkWhatsAppMessage::where('office_id', $office->id)->where('status', 'pending')->count());
    }
}
