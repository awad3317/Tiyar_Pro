<?php

namespace Tests\Feature;

use App\Enums\OutgoingParcelStatus;
use App\Enums\OutgoingPaymentType;
use App\Models\ExternalPartnerLink;
use App\Models\Office;
use App\Models\OutgoingParcel;
use App\Services\OutgoingParcelService;
use Database\Seeders\FeatureSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class OutgoingParcelOfflineSyncTest extends TestCase
{
    use DatabaseTransactions;

    protected Office $officeA;
    protected Office $officeB;
    protected Office $partner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(FeatureSeeder::class);

        $this->officeA = Office::create([
            'name'                  => 'مكتب أ (أوفلاين)',
            'branch_name'           => 'صنعاء',
            'whatsapp_sender_phone' => '770771101',
            'httpsms_from_phone'    => '+967770771101',
            'httpsms_api_key'       => 'test-off-a',
            'password'              => Hash::make('password123'),
            'is_active'             => true,
        ]);

        $this->officeB = Office::create([
            'name'                  => 'مكتب ب (أوفلاين)',
            'branch_name'           => 'عدن',
            'whatsapp_sender_phone' => '770771102',
            'httpsms_from_phone'    => '+967770771102',
            'httpsms_api_key'       => 'test-off-b',
            'password'              => Hash::make('password123'),
            'is_active'             => true,
        ]);

        $this->partner = Office::create([
            'name'                  => 'فرع الشريك',
            'branch_name'           => 'المكلا',
            'whatsapp_sender_phone' => '770771103',
            'httpsms_from_phone'    => '+967770771103',
            'httpsms_api_key'       => 'test-off-p',
            'password'              => Hash::make('password123'),
            'is_active'             => true,
        ]);

        foreach ([$this->officeA, $this->officeB] as $office) {
            $office->syncFeaturesStatus(['outgoing_parcels', 'sent_shipments']);
            $office->refreshFeaturesCache();
            $office->syncPartnerOffices([$this->partner->id]);
        }
    }

    public function test_per_office_sequential_numbering_and_global_receipt_code_uniqueness(): void
    {
        $service = app(OutgoingParcelService::class);

        $aSeqs = [];
        $bSeqs = [];
        $allGlobalCodes = [];

        for ($i = 1; $i <= 3; $i++) {
            $pa = $service->create($this->officeA, [
                'destination_office_id' => $this->partner->id,
                'sender_name'           => "مرسل أ {$i}",
                'sender_phone'          => '77111111' . $i,
                'recipient_name'        => "مستلم أ {$i}",
                'recipient_phone'       => '77222222' . $i,
                'package_type'          => 'كرتون',
                'cod_amount'            => 1000 * $i,
                'payment_type'          => 'paid',
            ]);

            $pb = $service->create($this->officeB, [
                'destination_office_id' => $this->partner->id,
                'sender_name'           => "مرسل ب {$i}",
                'sender_phone'          => '77333333' . $i,
                'recipient_name'        => "مستلم ب {$i}",
                'recipient_phone'       => '77444444' . $i,
                'package_type'          => 'كيس',
                'cod_amount'            => 2000 * $i,
                'payment_type'          => 'deferred',
            ]);

            $aSeqs[] = $pa->receipt_number;
            $bSeqs[] = $pb->receipt_number;

            $this->assertSame("O{$this->officeA->id}-{$i}", $pa->global_receipt_code);
            $this->assertSame("O{$this->officeB->id}-{$i}", $pb->global_receipt_code);
            $this->assertNull($pa->offline_printed_number);
            $this->assertNull($pb->offline_printed_number);

            $allGlobalCodes[] = $pa->global_receipt_code;
            $allGlobalCodes[] = $pb->global_receipt_code;
        }

        $this->assertSame(['1', '2', '3'], $aSeqs);
        $this->assertSame(['1', '2', '3'], $bSeqs);
        $this->assertCount(6, array_unique($allGlobalCodes));
    }

    public function test_idempotent_offline_sync_prevents_duplicates_and_sequence_bumps(): void
    {
        $clientUuid = (string) Str::uuid();
        $payload = [
            'client_uuid'           => $clientUuid,
            'receipt_number'        => 5,
            'destination_type'      => 'office',
            'destination_office_id' => $this->partner->id,
            'sender_name'           => 'أحمد أوفلاين',
            'sender_phone'          => '771234567',
            'recipient_name'        => 'سالم أوفلاين',
            'recipient_phone'       => '777654321',
            'package_type'          => 'ظرف مستندات',
            'cod_amount'            => 3500,
            'payment_type'          => 'paid',
        ];

        // 1. الإرسال الأول عبر store -> 201 Created
        $first = $this->actingAs($this->officeA, 'office')
            ->postJson(route('office.outgoing-parcels.store'), $payload)
            ->assertStatus(201)
            ->assertJsonPath('ok', true)
            ->assertJsonPath('idempotent', false)
            ->assertJsonPath('parcel.receipt_number', '5')
            ->assertJsonPath('parcel.global_receipt_code', "O{$this->officeA->id}-5")
            ->assertJsonPath('last_receipt_number', 5);

        $createdId = $first->json('parcel.id');

        // 2. إعادة إرسال نفس client_uuid عبر store -> 200 OK بدون إنشاء نسخة مكررة
        $this->actingAs($this->officeA, 'office')
            ->postJson(route('office.outgoing-parcels.store'), $payload)
            ->assertStatus(200)
            ->assertJsonPath('ok', true)
            ->assertJsonPath('idempotent', true)
            ->assertJsonPath('parcel.id', $createdId)
            ->assertJsonPath('parcel.receipt_number', '5')
            ->assertJsonPath('last_receipt_number', 5);

        // 3. إعادة إرسال نفس client_uuid عبر نقطة المزامنة /sync -> idempotent: true
        $this->actingAs($this->officeA, 'office')
            ->postJson(route('office.outgoing-parcels.sync'), [
                'parcels' => [$payload],
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('last_receipt_number', 5)
            ->assertJsonPath('results.0.status', 'synced')
            ->assertJsonPath('results.0.idempotent', true)
            ->assertJsonPath('results.0.parcel.id', $createdId);

        $this->assertSame(1, OutgoingParcel::where('office_id', $this->officeA->id)->count());
    }

    public function test_multi_device_offline_collision_assigns_next_sequence_and_preserves_printed_number(): void
    {
        $uuid1 = (string) Str::uuid();
        $uuid2 = (string) Str::uuid();

        $res = $this->actingAs($this->officeA, 'office')
            ->postJson(route('office.outgoing-parcels.sync'), [
                'parcels' => [
                    [
                        'client_uuid'           => $uuid1,
                        'receipt_number'        => 17,
                        'destination_type'      => 'office',
                        'destination_office_id' => $this->partner->id,
                        'sender_name'           => 'جهاز أول',
                        'sender_phone'          => '771110001',
                        'recipient_name'        => 'مستلم جهاز أول',
                        'recipient_phone'       => '772220001',
                        'package_type'          => 'كرتون 1',
                        'cod_amount'            => 1500,
                        'payment_type'          => 'paid',
                    ],
                    [
                        'client_uuid'           => $uuid2,
                        'receipt_number'        => 17,
                        'destination_type'      => 'office',
                        'destination_office_id' => $this->partner->id,
                        'sender_name'           => 'جهاز ثانٍ',
                        'sender_phone'          => '771110002',
                        'recipient_name'        => 'مستلم جهاز ثانٍ',
                        'recipient_phone'       => '772220002',
                        'package_type'          => 'كرتون 2',
                        'cod_amount'            => 2500,
                        'payment_type'          => 'deferred',
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('synced_count', 2)
            ->assertJsonPath('last_receipt_number', 18);

        $first = $res->json('results.0.parcel');
        $second = $res->json('results.1.parcel');

        $this->assertSame('17', $first['receipt_number']);
        $this->assertSame("O{$this->officeA->id}-17", $first['global_receipt_code']);
        $this->assertNull($first['offline_printed_number']);

        $this->assertSame('18', $second['receipt_number']);
        $this->assertSame("O{$this->officeA->id}-18", $second['global_receipt_code']);
        $this->assertSame(17, $second['offline_printed_number']);

        // 4. البحث في صفحة الصادر وفي البحث الشامل بـ global_receipt_code وبـ offline_printed_number
        $searchByGlobal = $this->actingAs($this->officeA, 'office')
            ->getJson(route('office.outgoing-parcels.index', ['q' => "O{$this->officeA->id}-18"]))
            ->assertOk()
            ->assertJsonPath('ok', true);
        $this->assertStringContainsString('مستلم جهاز ثانٍ', (string) $searchByGlobal->json('html'));
        $this->assertStringNotContainsString('مستلم جهاز أول', (string) $searchByGlobal->json('html'));

        $searchByPrinted = $this->actingAs($this->officeA, 'office')
            ->getJson(route('office.outgoing-parcels.index', ['q' => '17']))
            ->assertOk()
            ->assertJsonPath('ok', true);
        $this->assertStringContainsString('مستلم جهاز أول', (string) $searchByPrinted->json('html'));
        $this->assertStringContainsString('مستلم جهاز ثانٍ', (string) $searchByPrinted->json('html'));

        $this->actingAs($this->officeA, 'office')
            ->getJson(route('office.global-search', ['q' => "O{$this->officeA->id}-18"]))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('total', 1)
            ->assertJsonPath('outgoing.0.receipt_number', '18')
            ->assertJsonPath('outgoing.0.global_receipt_code', "O{$this->officeA->id}-18")
            ->assertJsonPath('outgoing.0.offline_printed_number', 17);

        $this->actingAs($this->officeA, 'office')
            ->getJson(route('office.global-search', ['q' => '17']))
            ->assertOk()
            ->assertJsonPath('total', 2);
    }

    public function test_bootstrap_endpoint_and_offline_print_ui_wiring(): void
    {
        $parcel = app(OutgoingParcelService::class)->create($this->officeA, [
            'destination_office_id' => $this->partner->id,
            'sender_name'           => 'مرسل البوتستراب',
            'sender_phone'          => '771999111',
            'recipient_name'        => 'مستلم البوتستراب',
            'recipient_phone'       => '772999222',
            'package_type'          => 'كيس كبير',
            'cod_amount'            => 4500,
            'payment_type'          => 'paid',
        ]);

        // نقطة التمهيد السريع /bootstrap
        $this->actingAs($this->officeA, 'office')
            ->getJson(route('office.outgoing-parcels.bootstrap'))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('office.id', $this->officeA->id)
            ->assertJsonPath('office.name', $this->officeA->name)
            ->assertJsonPath('last_receipt_number', 1)
            ->assertJsonPath('parcels.0.id', $parcel->id)
            ->assertJsonPath('parcels.0.receipt_number', '1')
            ->assertJsonPath('parcels.0.global_receipt_code', "O{$this->officeA->id}-1");

        // صفحة الطرود الصادرة تدعم الأوفلاين بالكامل وتخلو من رسالة المنع القديمة
        $page = $this->actingAs($this->officeA, 'office')
            ->get(route('office.outgoing-parcels.index'))
            ->assertOk();

        $page->assertSee('data-offline-capable="true"', false)
            ->assertSee('js/outgoing-receipt-print.js?v=2', false)
            ->assertSee('js/mursal-core.js?v=26', false)
            ->assertSee('MursalOutgoingReceiptPrint', false)
            ->assertDontSee('سند هذا الطرد غير محفوظ محلياً بعد');

        // التحقق من وجود ملف الطباعة الحرارية الأوفلاين وتحديث Service Worker
        $printJs = file_get_contents(public_path('js/outgoing-receipt-print.js'));
        $this->assertStringContainsString('MursalOutgoingReceiptPrint', $printJs);
        $this->assertStringContainsString('window.TiyarApp.printPage', $printJs);
        $this->assertStringContainsString('mursal-native-print-root', $printJs);

        $sw = file_get_contents(public_path('sw.js'));
        $this->assertStringContainsString("'/js/outgoing-receipt-print.js?v=2'", $sw);
        $this->assertStringContainsString("'/office/outgoing-parcels'", $sw);
    }

    public function test_external_partner_null_office_id_rows_do_not_conflict_with_composite_unique_index(): void
    {
        $link = ExternalPartnerLink::create([
            'office_id'      => $this->officeA->id,
            'partner_name'   => 'مكتب شريك خارجي',
            'partner_city'   => 'إب',
            'receipt_prefix' => 'EXT-',
            'token'          => Str::random(32),
            'is_active'      => true,
        ]);

        $id1 = (string) Str::uuid();
        $p1 = new OutgoingParcel([
            'office_id'                => null,
            'external_partner_link_id' => $link->id,
            'destination_office_id'    => $this->officeA->id,
            'sender_name'              => 'خارجي 1',
            'sender_phone'             => '771000111',
            'recipient_name'           => 'مستلم خارجي 1',
            'recipient_phone'          => '772000111',
            'package_type'             => 'طرد',
            'receipt_number'           => 'EXT-1',
            'global_receipt_code'      => 'EXT-' . $link->id . '-EXT-1-' . strtoupper(substr($id1, 0, 8)),
            'cod_amount'               => 1000,
            'payment_type'             => OutgoingPaymentType::PAID,
            'status'                   => OutgoingParcelStatus::IN_TRANSIT,
        ]);
        $p1->id = $id1;
        $p1->save();

        $id2 = (string) Str::uuid();
        $p2 = new OutgoingParcel([
            'office_id'                => null,
            'external_partner_link_id' => $link->id,
            'destination_office_id'    => $this->officeA->id,
            'sender_name'              => 'خارجي 2',
            'sender_phone'             => '771000222',
            'recipient_name'           => 'مستلم خارجي 2',
            'recipient_phone'          => '772000222',
            'package_type'             => 'طرد',
            'receipt_number'           => 'EXT-1',
            'global_receipt_code'      => 'EXT-' . $link->id . '-EXT-1-' . strtoupper(substr($id2, 0, 8)),
            'cod_amount'               => 2000,
            'payment_type'             => OutgoingPaymentType::DEFERRED,
            'status'                   => OutgoingParcelStatus::IN_TRANSIT,
        ]);
        $p2->id = $id2;
        $p2->save();

        $this->assertNotSame($p1->global_receipt_code, $p2->global_receipt_code);
        $this->assertDatabaseHas('outgoing_parcels', ['id' => $p1->id, 'office_id' => null]);
        $this->assertDatabaseHas('outgoing_parcels', ['id' => $p2->id, 'office_id' => null]);
    }
}
