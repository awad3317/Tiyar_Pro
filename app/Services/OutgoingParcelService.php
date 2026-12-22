<?php

namespace App\Services;

use App\Enums\OutgoingParcelStatus;
use App\Enums\OutgoingPaymentType;
use App\Enums\ParcelStatus;
use App\Models\Office;
use App\Models\OutgoingParcel;
use App\Models\Parcel;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Models\Shipment;

class OutgoingParcelService
{
    public function __construct(
        protected ParcelArrivalNotificationService $arrivalNotificationService
    ) {}

    /**
     * أعلى رقم سند تسلسلي حالي خاص بالمكتب (0 إن لم توجد طرود بعد).
     */
    public function getLastReceiptNumber(Office $office): int
    {
        return (int) OutgoingParcel::query()
            ->where('office_id', $office->id)
            ->selectRaw('MAX(CAST(receipt_number AS UNSIGNED)) as max_num')
            ->value('max_num');
    }

    /**
     * إنشاء طرد صادر جديد للمكتب بحالة pending مع توليد رقم سند تسلسلي خاص بالمكتب وكود عالمي فريد.
     */
    public function create(Office $office, array $data): OutgoingParcel
    {
        return $this->createOrSync($office, $data)['parcel'];
    }

    /**
     * إنشاء أو مزامنة طرد صادر بشكل Idempotent عبر client_uuid مع تخصيص تسلسلي آمن ومعالجة تصادم الأوفلاين.
     *
     * @return array{parcel: OutgoingParcel, idempotent: bool, last_receipt_number: int}
     */
    public function createOrSync(Office $office, array $data): array
    {
        $rawClientUuid = trim((string) ($data['client_uuid'] ?? ''));
        $clientUuid = $rawClientUuid !== '' ? strtolower($rawClientUuid) : null;

        $rawRequestedSeq = $data['receipt_number'] ?? null;
        $requestedSeq = null;
        if ($rawRequestedSeq !== null && $rawRequestedSeq !== '') {
            $cleanedSeq = ltrim(trim((string) $rawRequestedSeq), '#');
            if ($cleanedSeq !== '' && ctype_digit($cleanedSeq) && (int) $cleanedSeq > 0) {
                $requestedSeq = (int) $cleanedSeq;
            }
        }

        // فحص عدم التكرار أولاً قبل أي تحقق من الروابط (حتى لو تغيّرت علاقة شريك بعد إنشاء الطرد أوفلاين)
        if ($clientUuid !== null) {
            $existing = OutgoingParcel::query()
                ->where('client_uuid', $clientUuid)
                ->first();

            if ($existing !== null) {
                if ((int) $existing->office_id !== (int) $office->id) {
                    throw new DomainException('معرّف المزامنة (client_uuid) مستخدم بالفعل لمكتب آخر.');
                }

                return [
                    'parcel'              => $existing,
                    'idempotent'          => true,
                    'last_receipt_number' => $this->getLastReceiptNumber($office),
                ];
            }
        }

        $rawDestinationId = $data['destination_office_id'] ?? null;
        $destinationOfficeId = ($rawDestinationId !== null && $rawDestinationId !== '')
            ? (int) $rawDestinationId
            : null;

        $externalOfficeName = trim((string) ($data['external_office_name'] ?? ''));
        $externalOfficeName = $externalOfficeName !== '' ? $externalOfficeName : null;

        if ($destinationOfficeId !== null) {
            if ($destinationOfficeId === (int) $office->id) {
                throw new DomainException('لا يمكن إرسال الطرد إلى نفس المكتب.');
            }

            if (! Office::query()->whereKey($destinationOfficeId)->exists()) {
                throw new DomainException('المكتب المستلم المحدد غير موجود.');
            }

            $isLinkedActivePartner = $office->partnerOffices()
                ->where('offices.id', $destinationOfficeId)
                ->where('offices.is_active', true)
                ->exists();

            if (! $isLinkedActivePartner) {
                throw new DomainException('المكتب المستلم غير مرتبط بهذا المكتب.');
            }

            // وجهة داخلية معتمدة
            $externalOfficeName = null;
        } elseif ($externalOfficeName === null) {
            throw new DomainException('يجب تحديد مكتب مستلم داخل النظام أو إدخال اسم مكتب خارجي.');
        }

        if (! isset($data['cod_amount']) || $data['cod_amount'] === '' || ! is_numeric($data['cod_amount']) || (float) $data['cod_amount'] < 0) {
            throw new DomainException('يرجى إدخال المبلغ بشكل صحيح.');
        }
        $codAmount = (float) $data['cod_amount'];

        $rawPaymentType = $data['payment_type'] ?? null;
        $paymentType = $rawPaymentType instanceof OutgoingPaymentType
            ? $rawPaymentType
            : OutgoingPaymentType::tryFrom((string) $rawPaymentType);

        if ($paymentType === null) {
            throw new DomainException('يرجى تحديد حالة الدفع: محاسب أو آجل.');
        }

        $recipientName = trim((string) ($data['recipient_name'] ?? ''));
        $notes = trim((string) ($data['notes'] ?? ''));

        return DB::transaction(function () use (
            $office,
            $clientUuid,
            $requestedSeq,
            $destinationOfficeId,
            $externalOfficeName,
            $codAmount,
            $paymentType,
            $recipientName,
            $notes,
            $data
        ): array {
            Office::query()->whereKey($office->id)->lockForUpdate()->firstOrFail();

            // إعادة فحص Idempotency داخل القفل التزامني لمنع أي سباق بين طلبين متزامنين بنفس client_uuid
            if ($clientUuid !== null) {
                $existing = OutgoingParcel::query()
                    ->where('client_uuid', $clientUuid)
                    ->first();

                if ($existing !== null) {
                    if ((int) $existing->office_id !== (int) $office->id) {
                        throw new DomainException('معرّف المزامنة (client_uuid) مستخدم بالفعل لمكتب آخر.');
                    }

                    return [
                        'parcel'              => $existing,
                        'idempotent'          => true,
                        'last_receipt_number' => $this->getLastReceiptNumber($office),
                    ];
                }
            }

            $lastNumber = $this->getLastReceiptNumber($office);

            if ($requestedSeq !== null) {
                $isTaken = OutgoingParcel::query()
                    ->where('office_id', $office->id)
                    ->where('receipt_number', (string) $requestedSeq)
                    ->exists();

                if (! $isTaken) {
                    $finalSeq = $requestedSeq;
                    $offlinePrinted = null;
                } else {
                    $finalSeq = $lastNumber + 1;
                    $offlinePrinted = $requestedSeq;
                }
            } else {
                $finalSeq = $lastNumber + 1;
                $offlinePrinted = null;
            }

            $finalReceiptNumber = (string) $finalSeq;
            $globalReceiptCode = "O{$office->id}-{$finalSeq}";

            $parcel = OutgoingParcel::create([
                'client_uuid'            => $clientUuid,
                'office_id'              => $office->id,
                'destination_office_id'  => $destinationOfficeId,
                'external_office_name'   => $externalOfficeName,
                'sender_name'            => trim((string) ($data['sender_name'] ?? '')),
                'sender_phone'           => trim((string) ($data['sender_phone'] ?? '')),
                'recipient_name'         => $recipientName !== '' ? $recipientName : null,
                'recipient_phone'        => trim((string) ($data['recipient_phone'] ?? '')),
                'package_type'           => trim((string) ($data['package_type'] ?? 'طرد')) ?: 'طرد',
                'receipt_number'         => $finalReceiptNumber,
                'global_receipt_code'    => $globalReceiptCode,
                'offline_printed_number' => $offlinePrinted,
                'cod_amount'             => $codAmount,
                'payment_type'           => $paymentType,
                'notes'                  => $notes !== '' ? $notes : null,
                'status'                 => OutgoingParcelStatus::PENDING,
            ]);

            return [
                'parcel'              => $parcel,
                'idempotent'          => false,
                'last_receipt_number' => max($lastNumber, $finalSeq),
            ];
        });
    }

    /**
     * تعديل بيانات طرد صادر فقط عندما تكون حالته (في الانتظار) أو (في الطريق) وقبل استلامه ونسخه إلى جدول الطرود المستلمة،
     * مع إعادة حساب مجاميع ووجهات الشحنة تلقائياً إذا كان الطرد مضموماً إلى شحنة.
     */
    public function update(OutgoingParcel $parcel, Office $office, array $data): OutgoingParcel
    {
        $rawDestinationId = $data['destination_office_id'] ?? null;
        $destinationOfficeId = ($rawDestinationId !== null && $rawDestinationId !== '')
            ? (int) $rawDestinationId
            : null;

        $externalOfficeName = trim((string) ($data['external_office_name'] ?? ''));
        $externalOfficeName = $externalOfficeName !== '' ? $externalOfficeName : null;

        if ($destinationOfficeId !== null) {
            if ($destinationOfficeId === (int) $office->id) {
                throw new DomainException('لا يمكن إرسال الطرد إلى نفس المكتب.');
            }

            if (! Office::query()->whereKey($destinationOfficeId)->exists()) {
                throw new DomainException('المكتب المستلم المحدد غير موجود.');
            }

            $isSameExistingDestination = $parcel->destination_office_id !== null
                && (int) $parcel->destination_office_id === $destinationOfficeId;

            if (! $isSameExistingDestination) {
                $isLinkedActivePartner = $office->partnerOffices()
                    ->where('offices.id', $destinationOfficeId)
                    ->where('offices.is_active', true)
                    ->exists();

                if (! $isLinkedActivePartner) {
                    throw new DomainException('المكتب المستلم غير مرتبط بهذا المكتب.');
                }
            }

            $externalOfficeName = null;
        } elseif ($externalOfficeName === null) {
            throw new DomainException('يجب تحديد مكتب مستلم داخل النظام أو إدخال اسم مكتب خارجي.');
        }

        if (! isset($data['cod_amount']) || $data['cod_amount'] === '' || ! is_numeric($data['cod_amount']) || (float) $data['cod_amount'] < 0) {
            throw new DomainException('يرجى إدخال المبلغ بشكل صحيح.');
        }
        $codAmount = (float) $data['cod_amount'];

        $rawPaymentType = $data['payment_type'] ?? null;
        $paymentType = $rawPaymentType instanceof OutgoingPaymentType
            ? $rawPaymentType
            : OutgoingPaymentType::tryFrom((string) $rawPaymentType);

        if ($paymentType === null) {
            throw new DomainException('يرجى تحديد حالة الدفع: محاسب أو آجل.');
        }

        $recipientName = trim((string) ($data['recipient_name'] ?? ''));
        $notes = trim((string) ($data['notes'] ?? ''));

        return DB::transaction(function () use (
            $parcel,
            $office,
            $destinationOfficeId,
            $externalOfficeName,
            $codAmount,
            $paymentType,
            $recipientName,
            $notes,
            $data
        ): OutgoingParcel {
            $locked = OutgoingParcel::query()
                ->whereKey($parcel->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ((int) $locked->office_id !== (int) $office->id) {
                throw new DomainException('غير مصرح لك بتعديل هذا الطرد.');
            }

            if ($locked->linked_incoming_parcel_id !== null || $locked->status === OutgoingParcelStatus::RECEIVED) {
                throw new DomainException('لا يمكن تعديل بيانات الطرد لأنه تم استلامه بالفعل ونسخ بياناته لدى الفرع المستلم.');
            }

            if (! in_array($locked->status, [OutgoingParcelStatus::PENDING, OutgoingParcelStatus::IN_TRANSIT], true)) {
                throw new DomainException('يمكن تعديل بيانات الطرد فقط عندما تكون حالته (في الانتظار) أو (في الطريق).');
            }

            $locked->update([
                'destination_office_id' => $destinationOfficeId,
                'external_office_name'  => $externalOfficeName,
                'sender_name'           => trim((string) ($data['sender_name'] ?? '')),
                'sender_phone'          => trim((string) ($data['sender_phone'] ?? '')),
                'recipient_name'        => $recipientName !== '' ? $recipientName : null,
                'recipient_phone'       => trim((string) ($data['recipient_phone'] ?? '')),
                'package_type'          => trim((string) ($data['package_type'] ?? 'طرد')) ?: 'طرد',
                'cod_amount'            => $codAmount,
                'payment_type'          => $paymentType,
                'notes'                 => $notes !== '' ? $notes : null,
            ]);

            // إذا كان الطرد مضموماً لشحنة نعيد حساب المجاميع والوجهات فوراً لضمان تطابق الكشف
            if ($locked->shipment_id !== null) {
                $lockedShipment = Shipment::query()
                    ->whereKey($locked->shipment_id)
                    ->lockForUpdate()
                    ->first();

                if ($lockedShipment) {
                    $activeParcels = OutgoingParcel::with('destinationOffice:id,name,branch_name')
                        ->where('shipment_id', $lockedShipment->id)
                        ->where('status', '!=', OutgoingParcelStatus::CANCELLED->value)
                        ->get();

                    $totalPaid = 0.0;
                    $totalDeferred = 0.0;
                    $destinations = [];

                    foreach ($activeParcels as $p) {
                        $amount = (float) ($p->cod_amount ?? 0);
                        if ($p->payment_type === OutgoingPaymentType::DEFERRED) {
                            $totalDeferred += $amount;
                        } else {
                            $totalPaid += $amount;
                        }

                        $destLabel = $p->destinationLabel();
                        if ($destLabel !== '' && ! in_array($destLabel, $destinations, true)) {
                            $destinations[] = $destLabel;
                        }
                    }

                    $lockedShipment->update([
                        'parcels_count'         => $activeParcels->count(),
                        'total_paid_amount'     => round($totalPaid, 2),
                        'total_deferred_amount' => round($totalDeferred, 2),
                        'total_amount'          => round($totalPaid + $totalDeferred, 2),
                        'destinations_summary'  => $destinations,
                    ]);
                }
            }

            $parcel->refresh();

            return $locked;
        });
    }

    /**
     * يُمنع تحويل الطرد الصادر إلى (في الطريق) بشكل فردي؛ يجب ضمه إلى شحنة وإرسال الشحنة بالكامل.
     */
    public function markInTransit(OutgoingParcel $parcel, Office $office): OutgoingParcel
    {
        throw new DomainException('لا يمكن تحويل الطرد إلى "في الطريق" بشكل فردي؛ يجب ضمه إلى شحنة وإرسال الشحنة بالكامل.');
    }

    /**
     * تأكيد تسليم طرد صادر موجّه إلى مكتب خارجي.
     */
    public function markExternalDelivered(OutgoingParcel $parcel, Office $office): OutgoingParcel
    {
        return DB::transaction(function () use ($parcel, $office): OutgoingParcel {
            $locked = OutgoingParcel::query()
                ->whereKey($parcel->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ((int) $locked->office_id !== (int) $office->id) {
                throw new DomainException('غير مصرح لك بتعديل حالة هذا الطرد.');
            }

            if (! $locked->isExternal()) {
                throw new DomainException('هذا الإجراء مخصص للطرود الموجهة إلى مكاتب خارجية فقط.');
            }

            if ($locked->status !== OutgoingParcelStatus::IN_TRANSIT) {
                throw new DomainException('يمكن تأكيد التسليم الخارجي للطرود التي حالتها (في الطريق) فقط.');
            }

            $locked->update([
                'status' => OutgoingParcelStatus::DELIVERED,
            ]);
            Shipment::syncStatusById($locked->shipment_id);

            $parcel->refresh();

            return $locked;
        });
    }

    /**
     * إلغاء طرد صادر قبل استلامه بالفرع المستلم.
     */
    public function cancel(OutgoingParcel $parcel, Office $office): OutgoingParcel
    {
        return DB::transaction(function () use ($parcel, $office): OutgoingParcel {
            $locked = OutgoingParcel::query()
                ->whereKey($parcel->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ((int) $locked->office_id !== (int) $office->id) {
                throw new DomainException('غير مصرح لك بإلغاء هذا الطرد.');
            }

            if ($locked->linked_incoming_parcel_id !== null || $locked->status === OutgoingParcelStatus::RECEIVED) {
                throw new DomainException('لا يمكن إلغاء طرد تم استلامه وتحويله إلى طرد وارد.');
            }

            if ($locked->shipment_id !== null) {
                throw new DomainException('لا يمكن إلغاء الطرد وهو ضمن شحنة؛ يرجى إخراجه من الشحنة أولاً.');
            }

            if (! in_array($locked->status, [OutgoingParcelStatus::PENDING, OutgoingParcelStatus::IN_TRANSIT], true)) {
                throw new DomainException('يمكن إلغاء الطرد فقط عندما تكون حالته (في الانتظار) أو (في الطريق).');
            }

            $locked->update([
                'status'       => OutgoingParcelStatus::CANCELLED,
                'cancelled_at' => now(),
            ]);

            if ($locked->shipment_id) {
                Shipment::syncStatusById($locked->shipment_id);
            }

            $parcel->refresh();

            return $locked;
        });
    }

    /**
     * استلام الطرد الصادر في الفرع المستلم وتحويله تلقائياً إلى طرد وارد (Parcel)
     * مع حماية كاملة ضد الاستلام المزدوج وإطلاق إشعار الوصول بعد اعتماد المعاملة.
     */
    // public function receiveAtDestination(
    //     OutgoingParcel $outgoingParcel,
    //     Office $receivingOffice,
    //     bool $afterResponse = false,
    //     string $channel = 'both'
    // ): Parcel {
    //     $newParcel = DB::transaction(function () use ($outgoingParcel, $receivingOffice): Parcel {
    //         $locked = OutgoingParcel::with('office:id,name,branch_name')
    //             ->whereKey($outgoingParcel->id)
    //             ->lockForUpdate()
    //             ->firstOrFail();

    //         if ($locked->destination_office_id === null || (int) $locked->destination_office_id !== (int) $receivingOffice->id) {
    //             throw new DomainException('هذا الطرد غير موجّه إلى مكتبكم.');
    //         }

    //         if ($locked->linked_incoming_parcel_id !== null) {
    //             throw new DomainException('تم استلام هذا الطرد مسبقاً ولا يمكن استلامه مرة أخرى.');
    //         }

    //         if ($locked->status !== OutgoingParcelStatus::IN_TRANSIT) {
    //             throw new DomainException('لا يمكن استلام الطرد إلا عندما تكون حالته (في الطريق).');
    //         }

    //         $sourceOffice = $locked->office;
    //         $sourceBranch = trim((string) ($sourceOffice?->branch_name ?? ''));
    //         $sourceOfficeName = null;
    //         if ($sourceOffice) {
    //             $formatted = $sourceBranch !== ''
    //                 ? "{$sourceOffice->name} - {$sourceBranch}"
    //                 : $sourceOffice->name;
    //             $sourceOfficeName = mb_substr($formatted, 0, 100);
    //         }

    //         $sourceRegion = $sourceBranch !== '' ? mb_substr($sourceBranch, 0, 100) : null;

    //         // إذا كان الطرد (آجل - deferred) ينتقل المبلغ لتحصيله عند التسليم، أما إذا كان (محاسب - paid) فيكون null لعدم التحصيل مرتين
    //         $codAmount = ($locked->payment_type === OutgoingPaymentType::DEFERRED && $locked->cod_amount !== null)
    //             ? (float) $locked->cod_amount
    //             : null;

    //         $parcel = Parcel::create([
    //             'office_id'          => $receivingOffice->id,
    //             'recipient_name'     => $locked->recipient_name,
    //             'recipient_phone'    => $locked->recipient_phone,
    //             'package_type'       => $locked->package_type,
    //             'receipt_number'     => $locked->receipt_number,
    //             'cod_amount'         => $codAmount,
    //             'source_office_id'   => $locked->office_id,
    //             'source_office_name' => $sourceOfficeName,
    //             'source_region'      => $sourceRegion,
    //             'status'             => ParcelStatus::InOffice,
    //         ]);

    //         $locked->update([
    //             'status'                    => OutgoingParcelStatus::RECEIVED,
    //             'received_at'               => now(),
    //             'linked_incoming_parcel_id' => $parcel->id,
    //         ]);

    //         return $parcel;
    //     });

    //     $outgoingParcel->refresh();

    //     $triggerNotification = function () use ($newParcel, $receivingOffice, $outgoingParcel): void {
    //         try {
    //             $this->arrivalNotificationService->notifyArrival($newParcel, $receivingOffice, 'both');
    //         } catch (\Throwable $e) {
    //             Log::error("OutgoingParcelService::receiveAtDestination arrival notification failed for parcel #{$newParcel->id}: " . $e->getMessage(), [
    //                 'outgoing_parcel_id'  => $outgoingParcel->id,
    //                 'incoming_parcel_id'  => $newParcel->id,
    //                 'receiving_office_id' => $receivingOffice->id,
    //             ]);
    //         }
    //     };

    //     // في بيئة الإنتاج عند طلب afterResponse نرسل الرد فوراً للمتصفح وننفذ طلب httpSMS الخارجي بعد انتهاء الاستجابة
    //     if ($afterResponse && ! app()->runningUnitTests()) {
    //         dispatch($triggerNotification)->afterResponse();

    //         return $newParcel;
    //     }

    //     $triggerNotification();

    //     return $newParcel->fresh() ?? $newParcel;
    // }
  public function receiveAtDestination(
        OutgoingParcel $outgoingParcel,
        Office $receivingOffice,
        bool $afterResponse = false,
        string $channel = 'both',
        ?string $slotNumber = null
    ): Parcel {
        $channel = in_array($channel, ['sms', 'whatsapp', 'both'], true) ? $channel : 'both';
        $cleanSlot = ($receivingOffice->hasFeature('parcel_slot_number') && $slotNumber !== null && trim($slotNumber) !== '')
            ? mb_substr(trim($slotNumber), 0, 50)
            : null;

        $newParcel = DB::transaction(function () use ($outgoingParcel, $receivingOffice, $cleanSlot): Parcel {
            $locked = OutgoingParcel::with([
                'office:id,name,branch_name',
                'externalPartnerLink:id,partner_name,partner_city',
                'shipment:id,rejected_at',
            ])
                ->whereKey($outgoingParcel->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->destination_office_id === null || (int) $locked->destination_office_id !== (int) $receivingOffice->id) {
                throw new DomainException('هذا الطرد غير موجّه إلى مكتبكم.');
            }

            if ($locked->shipment && $locked->shipment->rejected_at !== null) {
                throw new DomainException('لا يمكن استلام طرد تابع لكشف مرفوض.');
            }

            if ($locked->linked_incoming_parcel_id !== null) {
                throw new DomainException('تم استلام هذا الطرد مسبقاً ولا يمكن استلامه مرة أخرى.');
            }

            if ($locked->status !== OutgoingParcelStatus::IN_TRANSIT) {
                throw new DomainException('لا يمكن استلام الطرد إلا عندما تكون حالته (في الطريق).');
            }

            $sourceOffice = $locked->office;
            $sourceOfficeName = null;
            $sourceRegion = null;

            if ($sourceOffice) {
                $sourceBranch = trim((string) ($sourceOffice->branch_name ?? ''));
                $formatted = $sourceBranch !== ''
                    ? "{$sourceOffice->name} - {$sourceBranch}"
                    : (string) $sourceOffice->name;
                $sourceOfficeName = mb_substr($formatted, 0, 100);
                $sourceRegion = $sourceBranch !== '' ? mb_substr($sourceBranch, 0, 100) : null;
            } elseif ($locked->externalPartnerLink) {
                $partner = $locked->externalPartnerLink;
                $partnerName = trim((string) ($partner->partner_name ?? ''));
                $partnerCity = trim((string) ($partner->partner_city ?? ''));

                if ($partnerName !== '') {
                    $formatted = $partnerCity !== '' ? "{$partnerName} - {$partnerCity}" : $partnerName;
                    $sourceOfficeName = mb_substr($formatted, 0, 100);
                }

                if ($partnerCity !== '') {
                    $sourceRegion = mb_substr($partnerCity, 0, 100);
                }
            }

            $codAmount = ($locked->payment_type === OutgoingPaymentType::DEFERRED && $locked->cod_amount !== null)
                ? (float) $locked->cod_amount
                : null;

            $parcel = Parcel::create([
                'office_id'          => $receivingOffice->id,
                'recipient_name'     => $locked->recipient_name,
                'recipient_phone'    => $locked->recipient_phone,
                'package_type'       => $locked->package_type,
                'receipt_number'     => $locked->receipt_number,
                'slot_number'        => $cleanSlot,
                'cod_amount'         => $codAmount,
                'source_office_id'   => $locked->office_id,
                'source_office_name' => $sourceOfficeName,
                'source_region'      => $sourceRegion,
                'status'             => ParcelStatus::InOffice,
            ]);

            $locked->update([
                'status'                    => OutgoingParcelStatus::RECEIVED,
                'received_at'               => now(),
                'linked_incoming_parcel_id' => $parcel->id,
            ]);

            if ($locked->shipment_id) {
                Shipment::syncStatusById($locked->shipment_id);
            }

            return $parcel;
        });

        $outgoingParcel->refresh();

        $triggerNotification = function () use ($newParcel, $receivingOffice, $outgoingParcel, $channel): void {
            try {
                $this->arrivalNotificationService->notifyArrival($newParcel, $receivingOffice, $channel);
            } catch (\Throwable $e) {
                Log::error("OutgoingParcelService::receiveAtDestination arrival notification failed for parcel #{$newParcel->id}: " . $e->getMessage(), [
                    'outgoing_parcel_id'  => $outgoingParcel->id,
                    'incoming_parcel_id'  => $newParcel->id,
                    'receiving_office_id' => $receivingOffice->id,
                    'channel'             => $channel,
                ]);
            }
        };

        if ($afterResponse && ! app()->runningUnitTests() && ! $receivingOffice->hasLocalSmsConfigured()) {
            dispatch($triggerNotification)->afterResponse();

            return $newParcel;
        }

        $triggerNotification();

        return $newParcel->fresh() ?? $newParcel;
    }
}
