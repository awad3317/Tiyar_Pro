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

    public function test_accepts_over_200_numbers_and_allows_duplicate_numbers_within_and_across_batches(): void
    {
        $office = $this->createOffice('770990122', true);

        $mockSms = $this->mock(HttpSmsService::class);
        $mockSms->shouldNotReceive('send');

        $this->actingAs($office, 'office')
            ->get(route('office.bulk_whatsapp.index'))
            ->assertOk()
            ->assertSee('اختيار الأرقام من جهات اتصال الجوال')
            ->assertSee('رحلة الزاجل رقم 2');

        // 350 رقم يمني + رقمين متكررين عمداً داخل نفس الدفعة = 352 رقم مقبول
        $phones = [];
        for ($i = 0; $i < 350; $i++) {
            $base = '77' . str_pad((string) (1000000 + $i), 7, '0', STR_PAD_LEFT);
            $phones[] = ($i % 2 === 0) ? ('+967 ' . $base) : ('0' . $base);
        }
        $phones[] = '771000000'; // تكرار مسموح داخل نفس الدفعة
        $phones[] = '771000000'; // تكرار ثالث مسموح
        $phones[] = '+966501234567'; // غير يمني يُستبعد فقط

        $parcelsBefore = Parcel::where('office_id', $office->id)->count();

        $this->actingAs($office, 'office')
            ->postJson(route('office.bulk_whatsapp.send'), [
                'phones' => $phones,
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('queued_count', 352);

        $this->assertSame($parcelsBefore, Parcel::where('office_id', $office->id)->count());

        $this->assertSame(352, BulkWhatsAppMessage::where('office_id', $office->id)->count());

        // إرسال دفعة ثانية لنفس الأرقام المتكررة مسبقاً — يجب أن تُقبل جميعها بدون أي حظر للتكرار
        $this->actingAs($office, 'office')
            ->postJson(route('office.bulk_whatsapp.send'), [
                'phones' => ['771000000', '771000001'],
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('queued_count', 2);

        $this->assertSame(354, BulkWhatsAppMessage::where('office_id', $office->id)->where('status', 'pending')->count());

        // التحقق من فواصل الحماية من الحظر لأول 45 عنصر (فاصل >= 55 ثانية + استراحة كل 20 رسالة)
        $sampleItems = BulkWhatsAppMessage::where('office_id', $office->id)
            ->orderBy('scheduled_at')
            ->limit(45)
            ->get();

        $prevTime = null;
        $humanBreaksDetected = 0;
        foreach ($sampleItems as $idx => $item) {
            $currTime = Carbon::parse($item->scheduled_at);
            if ($prevTime !== null) {
                $gapSeconds = $prevTime->diffInSeconds($currTime, false);
                $this->assertGreaterThanOrEqual(55, $gapSeconds, "Gap at index {$idx} must be >= 55s");
                if ($gapSeconds >= 355) {
                    $humanBreaksDetected++;
                }
            }
            $prevTime = $currTime;
        }
        $this->assertGreaterThanOrEqual(2, $humanBreaksDetected);

        // محاكاة حلول موعد أول رسالة وتشغيل أمر الطابور whatsapp:process-queue
        Http::fake([
            '*' => Http::response(['status' => 'success', 'messageId' => 'wa-msg-1'], 200),
        ]);

        $firstItem = $sampleItems->first();
        $firstItem->update(['scheduled_at' => now()->subSeconds(5)]);

        $this->artisan('whatsapp:process-queue')->assertSuccessful();

        $this->assertSame('sent', $firstItem->fresh()->status);
        $this->assertSame(353, BulkWhatsAppMessage::where('office_id', $office->id)->where('status', 'pending')->count());
    }
}
