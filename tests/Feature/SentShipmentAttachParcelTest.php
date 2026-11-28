<?php

namespace Tests\Feature;

use App\Enums\OutgoingParcelStatus;
use App\Enums\OutgoingPaymentType;
use App\Enums\ShipmentStatus;
use App\Models\Office;
use App\Models\OutgoingParcel;
use App\Models\Shipment;
use Database\Seeders\FeatureSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SentShipmentAttachParcelTest extends TestCase
{
    use DatabaseTransactions;

    protected Office $senderOffice;
    protected Office $targetOffice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(FeatureSeeder::class);

        $this->senderOffice = Office::create([
            'name'                  => 'مكتب الإرسال',
            'branch_name'           => 'صنعاء',
            'whatsapp_sender_phone' => '770500101',
            'httpsms_from_phone'    => '+967770500101',
            'httpsms_api_key'       => 'test-sender',
            'password'              => Hash::make('password123'),
            'is_active'             => true,
        ]);

        $this->targetOffice = Office::create([
            'name'                  => 'مكتب الاستقبال',
            'branch_name'           => 'عدن',
            'whatsapp_sender_phone' => '770500102',
            'httpsms_from_phone'    => '+967770500102',
            'httpsms_api_key'       => 'test-target',
            'password'              => Hash::make('password123'),
            'is_active'             => true,
        ]);

        $this->senderOffice->syncFeaturesStatus(['outgoing_parcels', 'sent_shipments']);
        $this->senderOffice->refreshFeaturesCache();
    }

    private function makePendingParcel(string $receipt, float $cod = 2000, OutgoingPaymentType $pay = OutgoingPaymentType::PAID): OutgoingParcel
    {
        return OutgoingParcel::create([
            'office_id'             => $this->senderOffice->id,
            'destination_office_id' => $this->targetOffice->id,
            'sender_name'           => 'المرسل',
            'sender_phone'          => '771111111',
            'recipient_name'        => 'المستلم ' . $receipt,
            'recipient_phone'       => '772222222',
            'package_type'          => 'كرتون ' . $receipt,
            'receipt_number'        => $receipt,
            'cod_amount'            => $cod,
            'payment_type'          => $pay,
            'status'                => OutgoingParcelStatus::PENDING,
        ]);
    }

    public function test_can_attach_parcels_to_draft_and_in_transit_shipments_but_not_received(): void
    {
        $p1 = $this->makePendingParcel('101', 3000, OutgoingPaymentType::PAID);
        $p2 = $this->makePendingParcel('102', 4500, OutgoingPaymentType::DEFERRED);
        $p3 = $this->makePendingParcel('103', 1500, OutgoingPaymentType::PAID);
        $p4 = $this->makePendingParcel('104', 2000, OutgoingPaymentType::PAID);

        // 1. إنشاء شحنة في الانتظار (draft) بطرد واحد
        $this->actingAs($this->senderOffice, 'office')
            ->postJson(route('office.shipments.sent.store'), [
                'driver_name'  => 'سائق 1',
                'driver_phone' => '773333333',
                'parcel_ids'   => [$p1->id],
                'dispatch_now' => false,
            ])
            ->assertStatus(201);

        $shipment = Shipment::where('office_id', $this->senderOffice->id)->latest('created_at')->firstOrFail();
        $this->assertSame(ShipmentStatus::DRAFT, $shipment->status);

        // زر الإضافة يظهر في صفحة تفاصيل الشحنة (في الانتظار)
        $this->actingAs($this->senderOffice, 'office')
            ->get(route('office.shipments.sent.show', $shipment))
            ->assertOk()
            ->assertSee('إضافة طرود للشحنة');

        // إضافة طرد إلى شحنة في الانتظار → يبقى الطرد بحالة pending وتتحدث المجاميع
        $this->actingAs($this->senderOffice, 'office')
            ->postJson(route('office.shipments.sent.attach-parcels', $shipment), [
                'parcel_ids' => [$p2->id],
            ])
            ->assertOk()
            ->assertJson(['ok' => true]);

        $shipment->refresh();
        $p2->refresh();
        $this->assertSame(2, (int) $shipment->parcels_count);
        $this->assertEquals(7500.0, (float) $shipment->total_amount);
        $this->assertSame($shipment->id, $p2->shipment_id);
        $this->assertSame(OutgoingParcelStatus::PENDING, $p2->status);

        // 2. شحن الكشف (في الطريق in_transit) وإضافة طرد ثالث → يتحول تلقائياً إلى in_transit مع dispatched_at
        $this->actingAs($this->senderOffice, 'office')
            ->postJson(route('office.shipments.sent.dispatch', $shipment))
            ->assertOk();

        $shipment->refresh();
        $this->assertSame(ShipmentStatus::IN_TRANSIT, $shipment->status);

        $this->actingAs($this->senderOffice, 'office')
            ->postJson(route('office.shipments.sent.attach-parcels', $shipment), [
                'parcel_ids' => [$p3->id],
            ])
            ->assertOk()
            ->assertJson(['ok' => true]);

        $shipment->refresh();
        $p3->refresh();
        $this->assertSame(3, (int) $shipment->parcels_count);
        $this->assertEquals(9000.0, (float) $shipment->total_amount);
        $this->assertSame(OutgoingParcelStatus::IN_TRANSIT, $p3->status);
        $this->assertNotNull($p3->dispatched_at);

        // 3. عند اكتمال الشحنة (received) يُمنع الإضافة بـ 422 ويختفي الزر من الواجهة
        $shipment->update(['status' => ShipmentStatus::RECEIVED, 'completed_at' => now()]);

        $this->actingAs($this->senderOffice, 'office')
            ->get(route('office.shipments.sent.show', $shipment))
            ->assertOk()
            ->assertDontSee('إضافة طرود للشحنة');

        $this->actingAs($this->senderOffice, 'office')
            ->postJson(route('office.shipments.sent.attach-parcels', $shipment), [
                'parcel_ids' => [$p4->id],
            ])
            ->assertStatus(422)
            ->assertJson([
                'ok'      => false,
                'message' => 'يمكن إضافة طرود للشحنة فقط عندما تكون في حالة (قيد التجهيز) أو (في الطريق).',
            ]);

        $this->assertNull($p4->fresh()->shipment_id);
    }
}
