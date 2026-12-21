@extends('office.layouts.app')

@section('title', 'كشف شحنة #' . $shipment->shipment_number)

@section('shell-class', 'bg-slate-50')

@section('content')
    @php
        $destList = is_array($shipment->destinations_summary) ? $shipment->destinations_summary : [];
        $activeParcels = $shipment->parcels->reject(fn($p) => $p->status === \App\Enums\OutgoingParcelStatus::CANCELLED);
        $activePaidTotal = round((float) $activeParcels->filter(fn($p) => ($p->payment_type instanceof \App\Enums\OutgoingPaymentType ? $p->payment_type : \App\Enums\OutgoingPaymentType::tryFrom((string) $p->payment_type)) !== \App\Enums\OutgoingPaymentType::DEFERRED)->sum('cod_amount'), 2);
        $activeDeferredTotal = round((float) $activeParcels->filter(fn($p) => ($p->payment_type instanceof \App\Enums\OutgoingPaymentType ? $p->payment_type : \App\Enums\OutgoingPaymentType::tryFrom((string) $p->payment_type)) === \App\Enums\OutgoingPaymentType::DEFERRED)->sum('cod_amount'), 2);
        $activeGrandTotal = round($activePaidTotal + $activeDeferredTotal, 2);

        $shipmentAllowsDetach = in_array(
            $shipment->status,
            [
                \App\Enums\ShipmentStatus::DRAFT,
                \App\Enums\ShipmentStatus::IN_TRANSIT,
                \App\Enums\ShipmentStatus::PARTIALLY_RECEIVED,
            ],
            true,
        );

        $hasAnyReceived = $shipment->parcels->contains(
            fn($p) => $p->linked_incoming_parcel_id !== null
                || in_array(
                    $p->status,
                    [\App\Enums\OutgoingParcelStatus::RECEIVED, \App\Enums\OutgoingParcelStatus::DELIVERED],
                    true,
                ),
        );

        $canDispatch = $shipment->status === \App\Enums\ShipmentStatus::DRAFT && $activeParcels->isNotEmpty();
        $canAttachParcels = isset($canAttachParcels)
            ? (bool) $canAttachParcels
            : in_array($shipment->status, [\App\Enums\ShipmentStatus::DRAFT, \App\Enums\ShipmentStatus::IN_TRANSIT], true);
        $availableParcels = $availableParcels ?? [];
        $canCancel =
            $shipment->status !== \App\Enums\ShipmentStatus::CANCELLED
            && in_array(
                $shipment->status,
                [\App\Enums\ShipmentStatus::DRAFT, \App\Enums\ShipmentStatus::IN_TRANSIT],
                true,
            )
            && !$hasAnyReceived;
    @endphp

    @push('styles')
        <style>
            @media print {
                @page {
                    size: A4 portrait;
                    margin: 10mm;
                }

                html,
                html.dark,
                body {
                    height: auto !important;
                    min-height: 0 !important;
                    margin: 0 !important;
                    padding: 0 !important;
                    background: #fff !important;
                    color: #0f172a !important;
                    color-scheme: light !important;
                    -webkit-print-color-adjust: exact;
                    print-color-adjust: exact;
                }

                header,
                footer,
                nav,
                .no-print {
                    display: none !important;
                }

                table.print-table thead {
                    display: table-header-group;
                }

                table.print-table tfoot {
                    display: table-footer-group;
                }

                table.print-table tr {
                    break-inside: avoid;
                    page-break-inside: avoid;
                }
            }
        </style>
    @endpush

    <main class="flex-1 p-3.5 lg:p-6 space-y-3.5 print:hidden"
        x-data="sentShipmentShowPage({
            availableParcels: @js($availableParcels),
            lookupUrl: @js(route('office.shipments.sent.lookup'))
        })"
        @keydown.escape.window="closeDetachModal(); closeCancelModal(); closeAttachModal()">

        {{-- شريط علوي للرجوع والطباعة المباشرة (مطابق لتطبيق المحاسب) --}}
        <div class="flex items-center justify-between gap-2 no-print">
            <a href="{{ route('office.shipments.sent.index') }}"
                class="inline-flex items-center gap-1.5 px-3 py-2 rounded-xl bg-white lg:dark:bg-[#24303F] border border-slate-200 lg:border-gray-200 lg:dark:border-slate-700/60 text-xs font-bold text-slate-700 lg:dark:text-slate-200 hover:text-primary lg:dark:hover:text-amber-400">
                <span class="material-symbols-outlined text-base">arrow_forward</span>
                <span>الشحنات المرسلة</span>
            </a>

            <button type="button" onclick="if (window.TiyarApp && typeof window.TiyarApp.printPage === 'function') { window.TiyarApp.printPage(); } else { window.print(); }"
                class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-primary lg:dark:bg-amber-500 text-secondary lg:dark:text-slate-950 text-xs font-extrabold hover:bg-slate-800 lg:dark:hover:bg-amber-400 active:scale-95 transition-all">
                <span class="material-symbols-outlined text-base">print</span>
                <span>طباعة الكشف</span>
            </button>
        </div>

        {{-- بطاقة ملخص الكشف --}}
        <div class="bg-white lg:dark:bg-[#24303F] border border-slate-200 lg:border-gray-200 lg:dark:border-slate-700/60 rounded-2xl p-4 space-y-3 shadow-xs">
            <div class="flex items-start justify-between gap-2 border-b border-slate-100 lg:dark:border-slate-700/60 pb-3">
                <div>
                    <p class="text-[10px] font-bold text-slate-400">كشف شحنة رسمي</p>
                    <h2 class="text-base font-black font-mono text-primary lg:dark:text-slate-100 mt-0.5">#{{ $shipment->shipment_number }}</h2>
                    <p class="text-[11px] font-bold text-slate-600 lg:dark:text-slate-400 mt-0.5">
                        الفرع المرسل: <span class="text-primary lg:dark:text-slate-200">{{ $shipment->senderOfficeLabel() }}</span>
                    </p>
                </div>
                <span
                    class="px-2.5 py-1 rounded-lg border text-[11px] font-extrabold {{ $shipment->status->badgeClass() }}">
                    {{ $shipment->status->label() }}
                </span>
            </div>

            <div class="grid grid-cols-2 gap-2 text-xs bg-slate-50 lg:dark:bg-[#1A222C] rounded-xl p-2.5 border border-slate-100 lg:dark:border-slate-700/50">
                <div>
                    <p class="text-[10px] text-slate-400 font-bold">اسم السائق</p>
                    <p class="font-extrabold text-slate-800 lg:dark:text-slate-100">{{ $shipment->driver_name }}</p>
                </div>
                <div class="border-r border-slate-200 lg:dark:border-slate-700/60 pr-2">
                    <p class="text-[10px] text-slate-400 font-bold">رقم السائق</p>
                    <a href="tel:{{ $shipment->driver_phone }}" class="font-mono font-bold text-primary lg:dark:text-amber-400"
                        dir="ltr">{{ $shipment->driver_phone }}</a>
                </div>
            </div>

            @if (count($destList) > 0)
                <div class="flex items-center gap-1.5 flex-wrap">
                    <span class="text-[11px] font-bold text-slate-400">الوجهات:</span>
                    @foreach ($destList as $d)
                        <span
                            class="px-2 py-0.5 rounded-md bg-slate-100 border border-slate-200 lg:dark:bg-slate-800 lg:dark:border-slate-700 text-[11px] font-bold text-slate-700 lg:dark:text-slate-200">{{ $d }}</span>
                    @endforeach
                </div>
            @endif

            {{-- المجاميع المالية (الطرود الفعّالة فقط) --}}
            <div class="grid grid-cols-3 gap-2 text-center pt-1">
                <div class="bg-amber-50 border border-amber-200 lg:dark:bg-amber-500/10 lg:dark:border-amber-500/25 rounded-xl p-2">
                    <p class="text-[10px] font-bold text-amber-700 lg:dark:text-amber-400">إجمالي الآجل</p>
                    <p class="text-sm font-mono font-black text-amber-900 lg:dark:text-amber-300">
                        {{ number_format($activeDeferredTotal) }} ر.ي
                    </p>
                </div>
                <div class="bg-emerald-50 border border-emerald-200 lg:dark:bg-emerald-500/10 lg:dark:border-emerald-500/25 rounded-xl p-2">
                    <p class="text-[10px] font-bold text-emerald-700 lg:dark:text-emerald-400">إجمالي المحاسب</p>
                    <p class="text-sm font-mono font-black text-emerald-900 lg:dark:text-emerald-300">
                        {{ number_format($activePaidTotal) }} ر.ي
                    </p>
                </div>
                <div class="bg-primary lg:dark:bg-[#1A222C] lg:dark:border lg:dark:border-slate-700/60 text-white rounded-xl p-2">
                    <p class="text-[10px] font-bold text-slate-300 lg:dark:text-slate-400">الإجمالي الكلي</p>
                    <p class="text-sm font-mono font-black text-secondary lg:dark:text-amber-400">
                        {{ number_format($activeGrandTotal) }} ر.ي
                    </p>
                </div>
            </div>

            {{-- أزرار الشحن والإلغاء (إن أمكن) --}}
            @if ($canDispatch || $canCancel)
                <div class="flex items-center gap-2 pt-2 border-t border-slate-100 lg:dark:border-slate-700/60 no-print">
                    @if ($canDispatch)
                        <form method="POST" action="{{ route('office.shipments.sent.dispatch', $shipment) }}"
                            @submit="if (typeof window.requireOnlineAction === 'function' && !window.requireOnlineAction()) { $event.preventDefault(); return; }"
                            class="flex-1">
                            @csrf
                            <button type="submit"
                                class="w-full py-2.5 rounded-xl bg-sky-600 hover:bg-sky-700 text-white text-xs font-extrabold flex items-center justify-center gap-1">
                                <span class="material-symbols-outlined text-base">local_shipping</span>
                                <span>شحن الكشف الآن</span>
                            </button>
                        </form>
                    @endif
                    @if ($canCancel)
                        <button type="button" @click="cancelModal.open = true"
                            class="{{ $canDispatch ? '' : 'flex-1' }} py-2.5 px-4 rounded-xl bg-rose-50 hover:bg-rose-100 border border-rose-200 text-rose-700 lg:dark:bg-rose-500/15 lg:dark:hover:bg-rose-500/25 lg:dark:border-rose-500/30 lg:dark:text-rose-400 text-xs font-extrabold flex items-center justify-center gap-1 transition-colors">
                            <span class="material-symbols-outlined text-base">cancel</span>
                            <span>إلغاء الكشف</span>
                        </button>
                    @endif
                </div>
            @endif
        </div>

        {{-- جدول/بطاقات الطرود داخل الشحنة --}}
        <div class="space-y-2" @click="handleParcelListClick($event)">
            <div class="flex items-center justify-between gap-2 px-1">
                <h3 class="text-xs font-extrabold text-slate-700 lg:dark:text-slate-200">
                    الطرود المضمومة ({{ $activeParcels->count() }})
                </h3>

                @if ($canAttachParcels)
                    <button type="button"
                        @click="openAttachModal()"
                        class="no-print inline-flex items-center gap-1 px-3 py-1.5 rounded-xl bg-amber-500 hover:bg-amber-600 text-slate-950 text-xs font-extrabold shadow-xs active:scale-95 transition-all">
                        <span class="material-symbols-outlined text-[16px]">add_box</span>
                        <span>إضافة طرود للشحنة</span>
                    </button>
                @endif
            </div>

            @forelse ($activeParcels as $parcel)
                @php
                    $paymentEnum =
                        $parcel->payment_type instanceof \App\Enums\OutgoingPaymentType
                        ? $parcel->payment_type
                        : \App\Enums\OutgoingPaymentType::tryFrom((string) $parcel->payment_type) ??
                        \App\Enums\OutgoingPaymentType::PAID;
                    $isReceived =
                        $parcel->status === \App\Enums\OutgoingParcelStatus::RECEIVED
                        || $parcel->linked_incoming_parcel_id !== null;
                    $canDetachParcel =
                        $shipmentAllowsDetach
                        && !$isReceived
                        && $parcel->status !== \App\Enums\OutgoingParcelStatus::DELIVERED;
                @endphp
                <div class="bg-white lg:dark:bg-[#24303F] border {{ $parcel->status->cardBorderClass() }} lg:border-gray-200 lg:dark:border-slate-700/60 rounded-2xl p-3 space-y-2 text-xs">
                    <div class="flex items-start justify-between gap-2">
                        <div class="min-w-0">
                            <div class="flex items-center gap-1.5 flex-wrap">
                                <span
                                    class="px-1.5 py-0.5 rounded bg-slate-100 lg:dark:bg-slate-800 font-mono text-[10px] font-black text-primary lg:dark:text-slate-100">سند
                                    #{{ $parcel->receipt_number }}</span>
                                <span class="font-extrabold text-slate-800 lg:dark:text-slate-100">{{ $parcel->package_type }}</span>
                            </div>
                            <p class="text-[10px] text-slate-500 lg:dark:text-slate-400 font-bold mt-0.5">الوجهة:
                                {{ $parcel->destinationLabel() }}
                            </p>
                        </div>

                        <div class="flex items-center gap-1.5 shrink-0">
                            @if ($office->hasFeature('outgoing_parcels'))
                                <button type="button" @click="printReceipt(@js(route('office.outgoing-parcels.receipt', $parcel)))"
                                    title="طباعة فورية للسند" aria-label="طباعة فورية للسند"
                                    class="no-print w-7 h-7 rounded-lg bg-primary hover:bg-slate-800 text-secondary lg:dark:bg-[#1A222C] lg:dark:hover:bg-amber-500 lg:dark:hover:text-slate-950 border border-primary lg:dark:border-slate-700 flex items-center justify-center transition-colors">
                                    <span class="material-symbols-outlined text-[15px]">print</span>
                                </button>

                                <button type="button"
                                    data-card-action="share-receipt-image"
                                    data-receipt-url="{{ route('office.outgoing-parcels.receipt', $parcel) }}"
                                    data-receipt-number="{{ $parcel->receipt_number }}"
                                    title="مشاركة صورة السند" aria-label="مشاركة صورة السند"
                                    class="no-print w-7 h-7 rounded-lg bg-sky-50 hover:bg-sky-600 text-sky-700 hover:text-white border border-sky-200/90 lg:dark:bg-sky-500/15 lg:dark:hover:bg-sky-500 lg:dark:text-sky-400 lg:dark:border-sky-500/30 flex items-center justify-center transition-colors disabled:opacity-50">
                                    <span class="material-symbols-outlined text-[15px]">share</span>
                                </button>
                            @endif
                            <span
                                class="px-2 py-0.5 rounded-md border text-[10px] font-extrabold {{ $parcel->status->badgeClass() }}">
                                {{ $isReceived ? 'تم الاستلام' : $parcel->status->label() }}
                            </span>
                        </div>
                    </div>

                    <div class="flex items-center justify-between pt-1.5 border-t border-slate-100 lg:dark:border-slate-700/60 text-[11px]">
                        <span class="text-slate-600 lg:dark:text-slate-300 font-bold">
                            المستلم: {{ $parcel->recipient_name ?: 'بدون اسم' }}
                            <span class="font-mono text-slate-400" dir="ltr">({{ $parcel->recipient_phone }})</span>
                        </span>
                        <span class="px-2 py-0.5 rounded-md border text-[10px] font-extrabold {{ $paymentEnum->badgeClass() }}">
                            {{ $paymentEnum->label() }}: {{ number_format((float) ($parcel->cod_amount ?? 0)) }} ر.ي
                        </span>
                    </div>

                    @if ($canDetachParcel)
                        <div class="pt-1 border-t border-slate-100 lg:dark:border-slate-700/60 flex justify-end no-print">
                            <button type="button" @click="openDetachModal(@js([
                                'url' => route('office.shipments.sent.detach-parcel', [$shipment, $parcel]),
                                'receipt' => $parcel->receipt_number,
                                'packageType' => $parcel->package_type,
                                'destination' => $parcel->destinationLabel(),
                            ]))"
                                class="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-xl bg-amber-50 hover:bg-amber-100 border border-amber-300 text-amber-800 lg:dark:bg-amber-500/15 lg:dark:hover:bg-amber-500/25 lg:dark:border-amber-500/30 lg:dark:text-amber-300 text-[11px] font-bold transition-colors active:scale-95">
                                <span class="material-symbols-outlined text-sm">link_off</span>
                                <span>إخراج من الشحنة</span>
                            </button>
                        </div>
                    @endif
                </div>
            @empty
                <div
                    class="bg-white lg:dark:bg-[#24303F] border border-dashed border-slate-200 lg:dark:border-slate-700/60 rounded-2xl p-6 text-center text-xs font-bold text-slate-400">
                    لا توجد طرود فعّالة متبقية داخل هذه الشحنة.
                </div>
            @endforelse
        </div>

        {{-- مودال إضافة طرود جديدة للشحنة (متاح فقط في حالتي في الانتظار / في الطريق) --}}
        @if ($canAttachParcels)
            <div x-show="attachModal.open" x-cloak
                class="fixed inset-0 z-50 flex items-end sm:items-center justify-center p-2 sm:p-4 no-print">
                <div class="fixed inset-0 bg-slate-950/60" @click="closeAttachModal()"></div>

                <div class="relative w-full max-w-lg max-h-[88vh] bg-white lg:dark:bg-[#24303F] rounded-3xl shadow-2xl border border-slate-200 lg:dark:border-slate-700/60 z-10 flex flex-col overflow-hidden text-right">
                    <div class="py-3 px-4 bg-primary lg:dark:bg-[#1C2434] lg:dark:border-b lg:dark:border-slate-700/60 text-white flex items-center justify-between shrink-0">
                        <div class="flex items-center gap-2 min-w-0">
                            <span class="material-symbols-outlined text-secondary text-xl">add_box</span>
                            <div class="min-w-0">
                                <h3 class="text-sm font-extrabold truncate">إضافة طرود إلى كشف #{{ $shipment->shipment_number }}</h3>
                                <p class="text-[10px] text-slate-300 truncate">
                                    {{ $shipment->status === \App\Enums\ShipmentStatus::IN_TRANSIT ? 'ستتحول الطرود المضافة تلقائياً إلى حالة (في الطريق)' : 'ستُضاف الطرود إلى هذه المسودة قبل الشحن' }}
                                </p>
                            </div>
                        </div>
                        <button type="button" @click="closeAttachModal()" :disabled="attachModal.submitting"
                            class="w-8 h-8 rounded-full bg-white/10 hover:bg-white/20 text-slate-200 flex items-center justify-center shrink-0">
                            <span class="material-symbols-outlined text-base">close</span>
                        </button>
                    </div>

                    <div class="flex-1 overflow-y-auto p-4 space-y-3">
                        {{-- 1. مسح الباركود أو إدخال رقم السند --}}
                        <div class="space-y-1.5">
                            <label class="block text-[11px] font-extrabold text-slate-600 lg:dark:text-slate-300">
                                مسح باركود الطرد أو إدخال رقم السند
                            </label>
                            <div class="flex gap-1.5">
                                <input type="text"
                                    x-ref="attachScanInput"
                                    x-model="attachModal.scanCode"
                                    @keydown.enter.prevent="handleAttachScan(attachModal.scanCode)"
                                    dir="ltr"
                                    autocomplete="off"
                                    placeholder="امسح الباركود أو اكتب رقم السند ثم Enter"
                                    class="flex-1 py-2 px-3 text-xs font-mono font-bold text-slate-800 lg:dark:text-slate-100 rounded-xl border border-slate-200 lg:dark:border-slate-700 bg-slate-50 lg:dark:bg-[#1A222C] focus:bg-white lg:dark:focus:bg-[#1A222C] outline-none focus:border-secondary">
                                <button type="button"
                                    @click="handleAttachScan(attachModal.scanCode)"
                                    :disabled="attachModal.isLookingUp"
                                    class="px-3.5 py-2 rounded-xl bg-primary text-secondary text-xs font-extrabold hover:opacity-95 disabled:opacity-50 shrink-0">
                                    <span x-text="attachModal.isLookingUp ? '...' : 'ضم'"></span>
                                </button>
                            </div>

                            <div x-show="attachModal.feedback.text" x-cloak
                                :class="attachModal.feedback.type === 'success'
                                    ? 'bg-emerald-50 border-emerald-200 text-emerald-800 lg:dark:bg-emerald-500/15 lg:dark:border-emerald-500/30 lg:dark:text-emerald-300'
                                    : 'bg-rose-50 border-rose-200 text-rose-800 lg:dark:bg-rose-500/15 lg:dark:border-rose-500/30 lg:dark:text-rose-300'"
                                class="px-2.5 py-2 rounded-xl border text-[11px] font-extrabold flex items-center gap-1.5">
                                <span class="material-symbols-outlined text-base shrink-0"
                                    x-text="attachModal.feedback.type === 'success' ? 'check_circle' : 'error'"></span>
                                <span x-text="attachModal.feedback.text"></span>
                            </div>
                        </div>

                        {{-- 2. الطرود المختارة للإضافة --}}
                        <div x-show="attachModal.selected.length > 0" class="space-y-1.5">
                            <p class="text-[11px] font-extrabold text-emerald-700 lg:dark:text-emerald-400">
                                الطرود المحددة للإضافة (<span x-text="attachModal.selected.length"></span>):
                            </p>
                            <div class="space-y-1.5 max-h-40 overflow-y-auto">
                                <template x-for="p in attachModal.selected" :key="p.id">
                                    <div class="bg-emerald-50/60 lg:dark:bg-emerald-500/10 border border-emerald-200 lg:dark:border-emerald-500/30 rounded-xl px-2.5 py-2 flex items-center justify-between gap-2 text-xs">
                                        <div class="min-w-0">
                                            <div class="flex items-center gap-1.5 flex-wrap">
                                                <span class="px-1.5 py-0.5 rounded bg-white lg:dark:bg-slate-800 font-mono text-[10px] font-black text-primary lg:dark:text-slate-100" x-text="'#' + p.receipt_number"></span>
                                                <span class="font-extrabold text-slate-800 lg:dark:text-slate-100 truncate" x-text="p.package_type"></span>
                                            </div>
                                            <p class="text-[10px] text-slate-500 lg:dark:text-slate-400 truncate mt-0.5"
                                                x-text="(p.destination_label || p.destination || '') + ' • ' + (p.recipient_name || 'بدون اسم')"></p>
                                        </div>
                                        <button type="button" @click="removeAttachParcel(p.id)" title="إزالة"
                                            class="w-7 h-7 rounded-lg bg-rose-50 hover:bg-rose-100 lg:dark:bg-rose-500/15 text-rose-600 lg:dark:text-rose-400 flex items-center justify-center shrink-0">
                                            <span class="material-symbols-outlined text-base">delete</span>
                                        </button>
                                    </div>
                                </template>
                            </div>
                        </div>

                        {{-- 3. اختيار يدوي من الطرود الصادرة المتاحة (في الانتظار) --}}
                        <div class="space-y-1.5">
                            <div class="flex items-center justify-between gap-2">
                                <span class="text-[11px] font-extrabold text-slate-600 lg:dark:text-slate-300">
                                    الطرود الصادرة المتاحة في الانتظار (<span x-text="unselectedAvailableParcels.length"></span>)
                                </span>
                            </div>

                            <input type="text"
                                x-model="attachModal.search"
                                placeholder="تصفية برقم السند أو المستلم أو الوجهة..."
                                class="w-full py-1.5 px-3 text-xs font-bold text-slate-700 lg:dark:text-slate-100 rounded-xl border border-slate-200 lg:dark:border-slate-700 bg-slate-50 lg:dark:bg-[#1A222C] outline-none focus:border-secondary">

                            <div class="bg-slate-50 lg:dark:bg-[#1A222C] border border-slate-200/80 lg:dark:border-slate-700/60 rounded-xl p-2 max-h-48 overflow-y-auto space-y-1.5">
                                <template x-if="unselectedAvailableParcels.length === 0">
                                    <p class="text-[11px] text-slate-400 text-center py-3 font-bold">
                                        لا توجد طرود صادرة إضافية في حالة (في الانتظار).
                                    </p>
                                </template>
                                <template x-for="p in unselectedAvailableParcels" :key="p.id">
                                    <button type="button" @click="selectAttachParcel(p)"
                                        class="w-full text-right bg-white lg:dark:bg-[#24303F] hover:bg-amber-50/70 lg:dark:hover:bg-amber-500/10 border border-slate-200 lg:dark:border-slate-700/60 rounded-xl px-2.5 py-2 flex items-center justify-between gap-2 text-[11px] transition-colors">
                                        <div class="min-w-0">
                                            <div class="flex items-center gap-1.5">
                                                <span class="font-mono font-black text-primary lg:dark:text-slate-100" x-text="'#' + p.receipt_number"></span>
                                                <span class="font-bold text-slate-700 lg:dark:text-slate-200 truncate" x-text="p.package_type"></span>
                                            </div>
                                            <p class="text-[10px] text-slate-400 truncate mt-0.5"
                                                x-text="(p.destination_label || p.destination || '') + ' • ' + (p.recipient_name || 'بدون اسم') + ' (' + (p.recipient_phone || '') + ')'"></p>
                                        </div>
                                        <span class="px-2 py-1 rounded-lg bg-amber-500 text-slate-950 font-extrabold shrink-0">+ ضم</span>
                                    </button>
                                </template>
                            </div>
                        </div>
                    </div>

                    <form method="POST"
                        action="{{ route('office.shipments.sent.attach-parcels', $shipment) }}"
                        @submit="if (typeof window.requireOnlineAction === 'function' && !window.requireOnlineAction()) { $event.preventDefault(); return; } attachModal.submitting = true"
                        class="shrink-0 border-t border-slate-100 lg:dark:border-slate-700/60 px-4 py-3 bg-white lg:dark:bg-[#24303F] flex items-center gap-2">
                        @csrf
                        <template x-for="p in attachModal.selected" :key="'hid-' + p.id">
                            <input type="hidden" name="parcel_ids[]" :value="p.id">
                        </template>
                        <button type="submit"
                            :disabled="attachModal.submitting || attachModal.selected.length === 0"
                            class="flex-1 py-2.5 px-4 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-extrabold shadow-md shadow-emerald-600/20 flex items-center justify-center gap-1.5 transition-all disabled:opacity-50">
                            <span class="material-symbols-outlined text-base">check_circle</span>
                            <span x-text="attachModal.submitting ? 'جاري الإضافة...' : ('تأكيد إضافة (' + attachModal.selected.length + ') طرد')"></span>
                        </button>
                        <button type="button" @click="closeAttachModal()" :disabled="attachModal.submitting"
                            class="py-2.5 px-4 rounded-xl bg-slate-100 hover:bg-slate-200 lg:dark:bg-slate-800 lg:dark:hover:bg-slate-700 text-slate-700 lg:dark:text-slate-200 text-xs font-bold">
                            إغلاق
                        </button>
                    </form>
                </div>
            </div>
        @endif

        {{-- مودال تأكيد إلغاء الكشف بالكامل --}}
        @if ($canCancel)
            <div x-show="cancelModal.open" x-cloak
                class="fixed inset-0 z-50 flex items-end sm:items-center justify-center p-3 sm:p-4 no-print">
                <div class="fixed inset-0 bg-slate-950/60" @click="closeCancelModal()"></div>

                <div
                    class="relative w-full max-w-sm bg-white lg:dark:bg-[#24303F] rounded-3xl p-5 shadow-2xl border border-slate-100 lg:dark:border-slate-700/60 z-10 flex flex-col gap-4 text-right">
                    <button type="button" @click="closeCancelModal()" :disabled="cancelModal.submitting"
                        class="absolute left-4 top-4 w-8 h-8 rounded-full bg-slate-100 hover:bg-slate-200 text-slate-400 lg:dark:bg-slate-800 lg:dark:hover:bg-slate-700 lg:dark:text-slate-300 flex items-center justify-center">
                        <span class="material-symbols-outlined text-base">close</span>
                    </button>

                    <div class="text-center pt-1">
                        <div
                            class="w-14 h-14 mx-auto rounded-2xl bg-rose-50 border border-rose-100 lg:dark:bg-rose-500/15 lg:dark:border-rose-500/30 text-rose-600 lg:dark:text-rose-400 flex items-center justify-center mb-3">
                            <span class="material-symbols-outlined text-3xl">cancel</span>
                        </div>
                        <h3 class="text-base font-extrabold text-slate-800 lg:dark:text-slate-100">إلغاء كشف الشحنة</h3>
                        <p class="text-xs text-slate-500 lg:dark:text-slate-400 mt-1 leading-relaxed">
                            سيتم إلغاء الكشف #{{ $shipment->shipment_number }} وتنزيل جميع الطرود بداخله وإرجاعها إلى حالة (في
                            الانتظار).
                        </p>
                    </div>

                    <form method="POST" action="{{ route('office.shipments.sent.cancel', $shipment) }}"
                        @submit="if (typeof window.requireOnlineAction === 'function' && !window.requireOnlineAction()) { $event.preventDefault(); return; } cancelModal.submitting = true"
                        class="flex flex-col gap-2">
                        @csrf
                        <button type="submit" :disabled="cancelModal.submitting"
                            class="w-full py-3 px-4 rounded-xl bg-rose-600 hover:bg-rose-700 text-white font-extrabold text-xs shadow-lg shadow-rose-600/25 flex items-center justify-center gap-1.5 disabled:opacity-50">
                            <span class="material-symbols-outlined text-base">cancel</span>
                            <span x-text="cancelModal.submitting ? 'جاري إلغاء الكشف...' : 'تأكيد إلغاء الكشف'"></span>
                        </button>
                        <button type="button" @click="closeCancelModal()" :disabled="cancelModal.submitting"
                            class="w-full py-2.5 px-4 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 lg:dark:bg-slate-800 lg:dark:hover:bg-slate-700 lg:dark:text-slate-200 font-bold text-xs">
                            تراجع
                        </button>
                    </form>
                </div>
            </div>
        @endif

        {{-- مودال تأكيد إخراج طرد من الشحنة --}}
        <div x-show="detachModal.open" x-cloak
            class="fixed inset-0 z-50 flex items-end sm:items-center justify-center p-3 sm:p-4 no-print">
            <div class="fixed inset-0 bg-slate-950/60" @click="closeDetachModal()"></div>

            <div
                class="relative w-full max-w-sm bg-white lg:dark:bg-[#24303F] rounded-3xl p-5 shadow-2xl border border-slate-100 lg:dark:border-slate-700/60 z-10 flex flex-col gap-4 text-right">
                <button type="button" @click="closeDetachModal()" :disabled="detachModal.submitting"
                    class="absolute left-4 top-4 w-8 h-8 rounded-full bg-slate-100 hover:bg-slate-200 text-slate-400 lg:dark:bg-slate-800 lg:dark:hover:bg-slate-700 lg:dark:text-slate-300 flex items-center justify-center">
                    <span class="material-symbols-outlined text-base">close</span>
                </button>

                <div class="text-center pt-1">
                    <div
                        class="w-14 h-14 mx-auto rounded-2xl bg-amber-50 border border-amber-200 lg:dark:bg-amber-500/15 lg:dark:border-amber-500/30 text-amber-600 lg:dark:text-amber-400 flex items-center justify-center mb-3">
                        <span class="material-symbols-outlined text-3xl">link_off</span>
                    </div>
                    <h3 class="text-base font-extrabold text-slate-800 lg:dark:text-slate-100">إخراج الطرد من الشحنة</h3>
                    <p class="text-xs text-slate-500 lg:dark:text-slate-400 mt-1">سيتم فك ارتباط الطرد وإعادته إلى قائمة (في الانتظار).</p>
                </div>

                <div class="bg-slate-50 lg:dark:bg-[#1A222C] rounded-2xl p-3 border border-slate-200/80 lg:dark:border-slate-700/60 space-y-1.5 text-xs">
                    <div class="flex items-center justify-between">
                        <span class="text-slate-400">رقم السند:</span>
                        <span class="font-mono font-bold text-slate-800 lg:dark:text-slate-100" x-text="'#' + detachModal.receipt"></span>
                    </div>
                    <div class="flex items-center justify-between">
                        <span class="text-slate-400">النوع:</span>
                        <span class="font-bold text-slate-700 lg:dark:text-slate-200" x-text="detachModal.packageType"></span>
                    </div>
                    <div class="flex items-center justify-between">
                        <span class="text-slate-400">الوجهة:</span>
                        <span class="font-bold text-amber-700 lg:dark:text-amber-400 truncate max-w-[180px]"
                            x-text="detachModal.destination"></span>
                    </div>
                </div>

                <form method="POST" :action="detachModal.url"
                    @submit="if (typeof window.requireOnlineAction === 'function' && !window.requireOnlineAction()) { $event.preventDefault(); return; } detachModal.submitting = true"
                    class="flex flex-col gap-2">
                    @csrf
                    <button type="submit" :disabled="detachModal.submitting"
                        class="w-full py-3 px-4 rounded-xl bg-amber-600 hover:bg-amber-700 text-white font-extrabold text-xs shadow-lg shadow-amber-600/25 flex items-center justify-center gap-1.5 disabled:opacity-50">
                        <span class="material-symbols-outlined text-base">link_off</span>
                        <span x-text="detachModal.submitting ? 'جاري الإخراج...' : 'تأكيد الإخراج من الشحنة'"></span>
                    </button>
                    <button type="button" @click="closeDetachModal()" :disabled="detachModal.submitting"
                        class="w-full py-2.5 px-4 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 lg:dark:bg-slate-800 lg:dark:hover:bg-slate-700 lg:dark:text-slate-200 font-bold text-xs">
                        تراجع
                    </button>
                </form>
            </div>
        </div>

    </main>

    {{-- قالب الطباعة الرسمي A4 (يظهر فقط عند الطباعة المباشرة — توأم كشف المحاسب تماماً) --}}
    <div class="hidden print:block w-full bg-white print:!bg-white print:!text-slate-900">
        @include('office.shipments.partials.sent-manifest-document', [
            'office' => $office,
            'shipment' => $shipment,
        ])
    </div>
@endsection
@push('scripts')
    <script>
        function sentShipmentShowPage(config = {}) {
            return {
                availableParcels: Array.isArray(config.availableParcels) ? config.availableParcels : [],
                lookupUrl: config.lookupUrl || '',
                cancelModal: { open: false, submitting: false },
                detachModal: { open: false, url: '#', receipt: '', packageType: '', destination: '', submitting: false },
                attachModal: {
                    open: false,
                    submitting: false,
                    isLookingUp: false,
                    scanCode: '',
                    search: '',
                    selected: [],
                    feedback: { type: '', text: '' },
                },

                get unselectedAvailableParcels() {
                    const selectedIds = new Set(this.attachModal.selected.map(p => String(p.id)));
                    const q = String(this.attachModal.search || '').trim().toLowerCase();
                    return this.availableParcels.filter(p => {
                        if (selectedIds.has(String(p.id))) return false;
                        if (!q) return true;
                        const hay = [p.receipt_number, p.package_type, p.recipient_name, p.recipient_phone, p.destination_label, p.destination]
                            .map(v => String(v || '').toLowerCase()).join(' ');
                        return hay.includes(q);
                    });
                },

                openAttachModal() {
                    this.attachModal.open = true;
                    this.attachModal.submitting = false;
                    this.attachModal.scanCode = '';
                    this.attachModal.search = '';
                    this.attachModal.feedback = { type: '', text: '' };
                    this.$nextTick(() => this.$refs.attachScanInput?.focus());
                },

                closeAttachModal() {
                    if (this.attachModal.submitting) return;
                    this.attachModal.open = false;
                },

                selectAttachParcel(parcel) {
                    if (!parcel || !parcel.id) return;
                    if (this.attachModal.selected.some(p => String(p.id) === String(parcel.id))) {
                        this.attachModal.feedback = { type: 'error', text: 'تم تحديد هذا الطرد مسبقاً (سند #' + parcel.receipt_number + ').' };
                        return;
                    }
                    this.attachModal.selected.push(parcel);
                    this.attachModal.feedback = { type: 'success', text: 'تمت إضافة سند #' + parcel.receipt_number + ' للقائمة.' };
                },

                removeAttachParcel(id) {
                    this.attachModal.selected = this.attachModal.selected.filter(p => String(p.id) !== String(id));
                },

                normalizeAttachCode(raw) {
                    const ar = ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'];
                    const fa = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];
                    const clean = String(raw || '')
                        .replace(/[٠-٩]/g, d => ar.indexOf(d))
                        .replace(/[۰-۹]/g, d => fa.indexOf(d))
                        .trim();
                    const m = clean.match(/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i);
                    return m ? m[0].toLowerCase() : clean.replace(/^#+/, '').trim();
                },

                async handleAttachScan(rawCode) {
                    const code = this.normalizeAttachCode(rawCode);
                    this.attachModal.scanCode = '';
                    this.attachModal.feedback = { type: '', text: '' };
                    if (!code) return;

                    // 1. بحث محلي فوري ضمن الطرود المتاحة
                    const localMatch = this.availableParcels.find(p =>
                        String(p.id || '').toLowerCase() === code.toLowerCase() ||
                        String(p.receipt_number || '').trim() === code
                    );
                    if (localMatch) {
                        this.selectAttachParcel(localMatch);
                        this.$nextTick(() => this.$refs.attachScanInput?.focus());
                        return;
                    }

                    // 2. استعلام سريع من السيرفر إن لم يكن ضمن القائمة المبدئية
                    if (!this.lookupUrl || !navigator.onLine) {
                        this.attachModal.feedback = { type: 'error', text: 'لم يتم العثور على طرد في الانتظار بهذا الرمز.' };
                        return;
                    }

                    this.attachModal.isLookingUp = true;
                    try {
                        const token = document.querySelector('meta[name="csrf-token"]')?.content || '';
                        const res = await fetch(this.lookupUrl, {
                            method: 'POST',
                            headers: {
                                'Accept': 'application/json',
                                'Content-Type': 'application/json',
                                'X-Requested-With': 'XMLHttpRequest',
                                'X-CSRF-TOKEN': token,
                            },
                            body: JSON.stringify({ code }),
                        });
                        const data = await res.json().catch(() => ({}));
                        if (!res.ok || !data.ok || !data.parcel) {
                            this.attachModal.feedback = { type: 'error', text: data.message || 'تعذر العثور على الطرد.' };
                            return;
                        }
                        if (!this.availableParcels.some(p => String(p.id) === String(data.parcel.id))) {
                            this.availableParcels.push(data.parcel);
                        }
                        this.selectAttachParcel(data.parcel);
                    } catch (_) {
                        this.attachModal.feedback = { type: 'error', text: 'تعذر الاتصال بالخادم لفحص الطرد.' };
                    } finally {
                        this.attachModal.isLookingUp = false;
                        this.$nextTick(() => this.$refs.attachScanInput?.focus());
                    }
                },

                handleParcelListClick(event) {
                    const btn = event.target?.closest('[data-card-action="share-receipt-image"]');
                    if (!btn) return;
                    const receiptUrl = btn.getAttribute('data-receipt-url');
                    const receiptNumber = btn.getAttribute('data-receipt-number') || '';
                    if (receiptUrl && typeof window.shareReceiptAsImage === 'function') {
                        window.shareReceiptAsImage(receiptUrl, receiptNumber, btn);
                    }
                },

                printReceipt(url) {
                    if (!url) return;
                    if (typeof window.requireOnlineAction === 'function' && !window.requireOnlineAction()) return;
                    const fallbackUrl = url + (url.includes('?') ? '&' : '?') + 'auto_print=1';
                    if (window.TiyarApp && typeof window.TiyarApp.printPage === 'function') {
                        window.location.href = fallbackUrl;
                        return;
                    }
                    try {
                        let iframe = document.getElementById('outgoing-receipt-print-iframe');
                        if (iframe) iframe.remove();
                        iframe = document.createElement('iframe');
                        iframe.id = 'outgoing-receipt-print-iframe';
                        iframe.setAttribute('aria-hidden', 'true');
                        iframe.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0;visibility:hidden;';
                        let printed = false;
                        iframe.onload = () => {
                            if (printed) return;
                            printed = true;
                            iframe.onload = null;
                            setTimeout(() => {
                                try {
                                    if (iframe.contentWindow) {
                                        iframe.contentWindow.focus();
                                        iframe.contentWindow.print();
                                    } else {
                                        window.open(fallbackUrl, '_blank');
                                    }
                                } catch (e) {
                                    window.open(fallbackUrl, '_blank');
                                }
                            }, 220);
                        };
                        iframe.onerror = () => window.open(fallbackUrl, '_blank');
                        iframe.src = url;
                        document.body.appendChild(iframe);
                    } catch (e) {
                        window.open(fallbackUrl, '_blank');
                    }
                },

                openDetachModal(data) {
                    this.detachModal = {
                        open: true,
                        url: data.url,
                        receipt: data.receipt || '',
                        packageType: data.packageType || '',
                        destination: data.destination || '',
                        submitting: false,
                    };
                },

                closeDetachModal() {
                    if (this.detachModal.submitting) return;
                    this.detachModal.open = false;
                },

                closeCancelModal() {
                    if (this.cancelModal.submitting) return;
                    this.cancelModal.open = false;
                }
            };
        }
    </script>
@endpush