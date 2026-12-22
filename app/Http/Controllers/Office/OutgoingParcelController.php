<?php

namespace App\Http\Controllers\Office;

use App\Enums\OutgoingParcelStatus;
use App\Enums\OutgoingPaymentType;
use App\Enums\ParcelStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Office\StoreOutgoingParcelRequest;
use App\Models\Office;
use App\Models\OutgoingParcel;
use App\Models\Shipment;
use App\Services\OutgoingParcelService;
use App\Services\ShipmentService;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class OutgoingParcelController extends Controller
{
    private const SELECT_COLUMNS = [
        'id',
        'client_uuid',
        'office_id',
        'shipment_id',
        'destination_office_id',
        'external_office_name',
        'sender_name',
        'sender_phone',
        'recipient_name',
        'recipient_phone',
        'package_type',
        'receipt_number',
        'global_receipt_code',
        'offline_printed_number',
        'cod_amount',
        'payment_type',
        'notes',
        'status',
        'linked_incoming_parcel_id',
        'dispatched_at',
        'received_at',
        'cancelled_at',
        'created_at',
    ];

    private const EAGER_RELATIONS = [
        'destinationOffice:id,name,branch_name',
        'linkedIncomingParcel:id,status,delivered_at',
        'shipment:id,shipment_number,status',
    ];

    private const NO_CACHE_HEADERS = [
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma'        => 'no-cache',
        'Vary'          => 'Accept, X-Requested-With',
    ];

    public function index(Request $request)
    {
        /** @var Office $office */
        $office = Auth::guard('office')->user();

        $statusFilter = (string) $request->query('status', 'all');
        $rawSearch = trim((string) $request->query('q', ''));
        $eastern = ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩', '۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];
        $western = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9', '0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];
        $search = str_replace($eastern, $western, $rawSearch);

        $query = OutgoingParcel::query()
            ->select(self::SELECT_COLUMNS)
            ->where('office_id', $office->id)
            ->with(self::EAGER_RELATIONS);

        $allowedStatuses = array_map(
            static fn (OutgoingParcelStatus $s) => $s->value,
            OutgoingParcelStatus::cases()
        );

        if (in_array($statusFilter, $allowedStatuses, true)) {
            $query->where('status', $statusFilter);
        } else {
            $statusFilter = 'all';
        }

        if ($search !== '') {
            $cleanReceiptSearch = ltrim($search, '#');
            $like = '%' . $search . '%';
            $receiptLike = '%' . ($cleanReceiptSearch !== '' ? $cleanReceiptSearch : $search) . '%';
            $query->where(function ($sub) use ($like, $receiptLike) {
                $sub->where('sender_name', 'like', $like)
                    ->orWhere('sender_phone', 'like', $like)
                    ->orWhere('recipient_name', 'like', $like)
                    ->orWhere('recipient_phone', 'like', $like)
                    ->orWhere('receipt_number', 'like', $receiptLike)
                    ->orWhere('global_receipt_code', 'like', $receiptLike)
                    ->orWhere('offline_printed_number', 'like', $receiptLike)
                    ->orWhere('external_office_name', 'like', $like);
            });
        }

        $counts = $this->getStatusCounts($office);
        $parcels = $query->latest('created_at')->paginate(20)->appends($request->except(['_t', 'page']));

        // استجابة JSON خفيفة للبحث والتصفية الفورية بدون إعادة تحميل الصفحة أو استعلام الفروع مجدداً
        if ($request->expectsJson() || $request->ajax()) {
            return response()
                ->json([
                    'ok'            => true,
                    'status_filter' => $statusFilter,
                    'search'        => $search,
                    'counts'        => $counts,
                    'html'          => view('office.outgoing_parcels.partials.cards-list', compact('parcels'))->render(),
                ])
                ->withHeaders(self::NO_CACHE_HEADERS);
        }

        $destinationOffices = $office->partnerOffices()
            ->where('offices.is_active', true)
            ->orderBy('offices.name')
            ->orderBy('offices.branch_name')
            ->get(['offices.id', 'offices.name', 'offices.branch_name', 'offices.manager_phone', 'offices.whatsapp_sender_phone']);

        $lastReceiptNumber = app(OutgoingParcelService::class)->getLastReceiptNumber($office);
        $officePrintProfile = $this->buildOfficePrintProfile($office);
        $officesPayload = $this->buildDestinationOfficesPayload($destinationOffices);
        $initialOfflineParcels = $parcels->getCollection()
            ->map(fn (OutgoingParcel $p) => $this->serializeParcelForOffline($p))
            ->values()
            ->all();

        return response()
            ->view('office.outgoing_parcels.index', compact(
                'office',
                'parcels',
                'counts',
                'destinationOffices',
                'statusFilter',
                'search',
                'lastReceiptNumber',
                'officePrintProfile',
                'officesPayload',
                'initialOfflineParcels'
            ))
            ->withHeaders(self::NO_CACHE_HEADERS);
    }

    /**
     * نقطة التمهيد السريع للطرود الصادرة (Offline Bootstrap):
     * تعيد ملف هوية المكتب للطباعة الحرارية، وآخر رقم سند متسلسل، وآخر الطرود الصادرة الجاهزة للطباعة أوفلاين.
     */
    public function bootstrap(OutgoingParcelService $service): JsonResponse
    {
        /** @var Office $office */
        $office = Auth::guard('office')->user();

        $destinationOffices = $office->partnerOffices()
            ->where('offices.is_active', true)
            ->orderBy('offices.name')
            ->orderBy('offices.branch_name')
            ->get(['offices.id', 'offices.name', 'offices.branch_name', 'offices.manager_phone', 'offices.whatsapp_sender_phone']);

        $parcels = OutgoingParcel::query()
            ->select(self::SELECT_COLUMNS)
            ->where('office_id', $office->id)
            ->with(self::EAGER_RELATIONS)
            ->latest('created_at')
            ->limit(300)
            ->get()
            ->map(fn (OutgoingParcel $p) => $this->serializeParcelForOffline($p))
            ->values()
            ->all();

        return response()
            ->json([
                'ok'                  => true,
                'office'              => $this->buildOfficePrintProfile($office),
                'last_receipt_number' => $service->getLastReceiptNumber($office),
                'counts'              => $this->getStatusCounts($office),
                'destination_offices' => $this->buildDestinationOfficesPayload($destinationOffices),
                'parcels'             => $parcels,
                'server_time'         => now()->toIso8601String(),
            ])
            ->withHeaders(self::NO_CACHE_HEADERS);
    }

    /**
     * مزامنة دفعة طرود صادرة أُنشئت أوفلاين بترتيب زمني مع ضمان عدم التكرار ومعالجة تصادم الأرقام.
     */
    public function sync(Request $request, OutgoingParcelService $service): JsonResponse
    {
        /** @var Office $office */
        $office = Auth::guard('office')->user();

        $rawItems = $request->input('parcels', $request->input('operations', []));
        if (! is_array($rawItems)) {
            return response()->json([
                'ok'      => false,
                'message' => 'تنسيق بيانات المزامنة غير صالح.',
            ], 422)->withHeaders(self::NO_CACHE_HEADERS);
        }

        if (count($rawItems) > 100) {
            return response()->json([
                'ok'      => false,
                'message' => 'الحد الأقصى للدفعة الواحدة في المزامنة هو 100 طرد.',
            ], 422)->withHeaders(self::NO_CACHE_HEADERS);
        }

        $results = [];
        $syncedCount = 0;

        foreach ($rawItems as $rawItem) {
            if (! is_array($rawItem)) {
                continue;
            }

            $payload = isset($rawItem['payload']) && is_array($rawItem['payload'])
                ? $rawItem['payload']
                : $rawItem;

            $normalized = $this->normalizeSyncParcelInput($payload);
            $itemClientUuid = $normalized['client_uuid'] ?? null;

            // فحص مبكر لـ Idempotency حتى لو تغيرت صلاحية شريك سابقاً
            if ($itemClientUuid !== null) {
                $existing = OutgoingParcel::query()
                    ->where('client_uuid', $itemClientUuid)
                    ->first();

                if ($existing !== null) {
                    if ((int) $existing->office_id !== (int) $office->id) {
                        $results[] = [
                            'client_uuid' => $itemClientUuid,
                            'status'      => 'error',
                            'message'     => 'معرّف المزامنة (client_uuid) مستخدم بالفعل لمكتب آخر.',
                        ];
                        continue;
                    }

                    $existing->load(self::EAGER_RELATIONS);
                    $results[] = [
                        'client_uuid' => $itemClientUuid,
                        'status'      => 'synced',
                        'idempotent'  => true,
                        'parcel'      => $this->serializeParcelForOffline($existing),
                        'message'     => 'تمت مزامنة هذا الطرد مسبقاً.',
                    ];
                    $syncedCount++;
                    continue;
                }
            }

            $validator = Validator::make($normalized, [
                'client_uuid'           => ['nullable', 'uuid'],
                'receipt_number'        => ['nullable', 'integer', 'min:1'],
                'destination_type'      => ['required', Rule::in(['office', 'external'])],
                'destination_office_id' => ['required_if:destination_type,office', 'nullable', 'integer'],
                'external_office_name'  => ['required_if:destination_type,external', 'nullable', 'string', 'max:255'],
                'sender_name'           => ['required', 'string', 'max:255'],
                'sender_phone'          => ['required', 'regex:/^7[01378]\d{7}$/'],
                'recipient_name'        => ['nullable', 'string', 'max:255'],
                'recipient_phone'       => ['required', 'regex:/^7[01378]\d{7}$/'],
                'package_type'          => ['required', 'string', 'max:255'],
                'cod_amount'            => ['required', 'numeric', 'min:0'],
                'payment_type'          => ['required', Rule::in(['paid', 'deferred'])],
                'notes'                 => ['nullable', 'string', 'max:1000'],
            ]);

            if ($validator->fails()) {
                $results[] = [
                    'client_uuid' => $itemClientUuid,
                    'status'      => 'error',
                    'message'     => (string) $validator->errors()->first(),
                ];
                continue;
            }

            $validated = $validator->validated();
            if ($validated['destination_type'] === 'office') {
                $validated['external_office_name'] = null;
            } else {
                $validated['destination_office_id'] = null;
            }

            try {
                $outcome = $service->createOrSync($office, $validated);
                $parcel = $outcome['parcel']->fresh(self::EAGER_RELATIONS) ?? $outcome['parcel']->load(self::EAGER_RELATIONS);
                $results[] = [
                    'client_uuid' => $itemClientUuid ?? $parcel->client_uuid,
                    'status'      => 'synced',
                    'idempotent'  => (bool) $outcome['idempotent'],
                    'parcel'      => $this->serializeParcelForOffline($parcel),
                    'message'     => $outcome['idempotent']
                        ? 'تمت مزامنة هذا الطرد مسبقاً.'
                        : ($parcel->offline_printed_number !== null
                            ? "تمت المزامنة واعتماد رقم #{$parcel->receipt_number} بدلاً من #{$parcel->offline_printed_number} لتفادي التعارض."
                            : "تمت مزامنة الطرد بنجاح (#{$parcel->receipt_number})."),
                ];
                $syncedCount++;
            } catch (DomainException $e) {
                $results[] = [
                    'client_uuid' => $itemClientUuid,
                    'status'      => 'error',
                    'message'     => $e->getMessage(),
                ];
            }
        }

        return response()
            ->json([
                'ok'                  => true,
                'synced_count'        => $syncedCount,
                'last_receipt_number' => $service->getLastReceiptNumber($office),
                'counts'              => $this->getStatusCounts($office),
                'results'             => $results,
                'server_time'         => now()->toIso8601String(),
            ])
            ->withHeaders(self::NO_CACHE_HEADERS);
    }

    public function store(StoreOutgoingParcelRequest $request, OutgoingParcelService $service)
    {
        /** @var Office $office */
        $office = Auth::guard('office')->user();
        $validated = $request->validated();

        if (($validated['destination_type'] ?? 'office') === 'office') {
            $validated['external_office_name'] = null;
        } else {
            $validated['destination_office_id'] = null;
        }

        try {
            $outcome = $service->createOrSync($office, $validated);
            $created = $outcome['parcel'];
            $isIdempotent = (bool) $outcome['idempotent'];
            $lastReceiptNumber = (int) $outcome['last_receipt_number'];

            if ($request->expectsJson() || $request->ajax()) {
                $created = $created->fresh(self::EAGER_RELATIONS) ?? $created->load(self::EAGER_RELATIONS);

                return response()
                    ->json([
                        'ok'                  => true,
                        'idempotent'          => $isIdempotent,
                        'last_receipt_number' => $lastReceiptNumber,
                        'message'             => $isIdempotent
                            ? 'تمت مزامنة هذا الطرد مسبقاً.'
                            : 'تم تسجيل الطرد الصادر بنجاح.',
                        'parcel_id'           => $created->id,
                        'status'              => $created->status->value,
                        'counts'              => $this->getStatusCounts($office),
                        'parcel'              => $this->serializeParcelForOffline($created),
                        'card_html'           => view('office.outgoing_parcels.partials.parcel-card', ['parcel' => $created])->render(),
                    ], $isIdempotent ? 200 : 201)
                    ->withHeaders(self::NO_CACHE_HEADERS);
            }

            return redirect()
                ->route('office.outgoing-parcels.index')
                ->with('success', 'تم تسجيل الطرد الصادر بنجاح.');
        } catch (DomainException|AuthorizationException $e) {
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'ok'      => false,
                    'message' => $e->getMessage(),
                ], 422);
            }

            return redirect()
                ->back()
                ->withInput()
                ->with('error', $e->getMessage());
        }
    }

    public function update(StoreOutgoingParcelRequest $request, OutgoingParcel $outgoingParcel, OutgoingParcelService $service)
    {
        /** @var Office $office */
        $office = Auth::guard('office')->user();

        if ((int) $outgoingParcel->office_id !== (int) $office->id) {
            abort(403, 'غير مصرح لك بإدارة هذا الطرد.');
        }

        $validated = $request->validated();
        if (($validated['destination_type'] ?? 'office') === 'office') {
            $validated['external_office_name'] = null;
        } else {
            $validated['destination_office_id'] = null;
        }

        try {
            $updated = $service->update($outgoingParcel, $office, $validated);

            if ($request->expectsJson() || $request->ajax()) {
                $updated = $updated->fresh(self::EAGER_RELATIONS) ?? $updated->load(self::EAGER_RELATIONS);

                return response()
                    ->json([
                        'ok'        => true,
                        'message'   => 'تم تحديث بيانات الطرد الصادر بنجاح.',
                        'parcel_id' => $updated->id,
                        'status'    => $updated->status->value,
                        'counts'    => $this->getStatusCounts($office),
                        'parcel'    => $this->formatParcelJson($updated),
                        'card_html' => view('office.outgoing_parcels.partials.parcel-card', ['parcel' => $updated])->render(),
                    ])
                    ->withHeaders(self::NO_CACHE_HEADERS);
            }

            return redirect()
                ->route('office.outgoing-parcels.index')
                ->with('success', 'تم تحديث بيانات الطرد الصادر بنجاح.');
        } catch (DomainException|AuthorizationException $e) {
            if ($request->expectsJson() || $request->ajax()) {
                return response()
                    ->json([
                        'ok'      => false,
                        'message' => $e->getMessage(),
                    ], 422)
                    ->withHeaders(self::NO_CACHE_HEADERS);
            }

            return redirect()
                ->back()
                ->withInput()
                ->with('error', $e->getMessage());
        }
    }

    public function dispatch(Request $request, OutgoingParcel $outgoingParcel, OutgoingParcelService $service)
    {
        /** @var Office $office */
        $office = Auth::guard('office')->user();

        if ((int) $outgoingParcel->office_id !== (int) $office->id) {
            abort(403, 'غير مصرح لك بإدارة هذا الطرد.');
        }

        try {
            $updated = $service->markInTransit($outgoingParcel, $office);

            if ($request->expectsJson() || $request->ajax()) {
                $updated->load(self::EAGER_RELATIONS);

                return response()->json([
                    'ok'        => true,
                    'message'   => 'تم تحديث حالة الطرد إلى (في الطريق) بنجاح.',
                    'counts'    => $this->getStatusCounts($office),
                    'parcel'    => $this->formatParcelJson($updated),
                    'card_html' => view('office.outgoing_parcels.partials.parcel-card', ['parcel' => $updated])->render(),
                ]);
            }

            return redirect()
                ->back()
                ->with('success', 'تم تحديث حالة الطرد إلى (في الطريق) بنجاح.');
        } catch (DomainException|AuthorizationException $e) {
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'ok'      => false,
                    'message' => $e->getMessage(),
                ], 422);
            }

            return redirect()
                ->back()
                ->with('error', $e->getMessage());
        }
    }

    public function deliverExternal(Request $request, OutgoingParcel $outgoingParcel, OutgoingParcelService $service)
    {
        /** @var Office $office */
        $office = Auth::guard('office')->user();

        if ((int) $outgoingParcel->office_id !== (int) $office->id) {
            abort(403, 'غير مصرح لك بإدارة هذا الطرد.');
        }

        try {
            $updated = $service->markExternalDelivered($outgoingParcel, $office);

            if ($request->expectsJson() || $request->ajax()) {
                $updated = $updated->fresh(self::EAGER_RELATIONS) ?? $updated->load(self::EAGER_RELATIONS);

                return response()
                    ->json([
                        'ok'        => true,
                        'message'   => 'تم تأكيد تسليم الطرد للمكتب الخارجي بنجاح.',
                        'parcel_id' => $updated->id,
                        'status'    => $updated->status->value,
                        'counts'    => $this->getStatusCounts($office),
                        'parcel'    => $this->formatParcelJson($updated),
                        'card_html' => view('office.outgoing_parcels.partials.parcel-card', ['parcel' => $updated])->render(),
                    ])
                    ->withHeaders(self::NO_CACHE_HEADERS);
            }

            return redirect()
                ->back()
                ->with('success', 'تم تأكيد تسليم الطرد للمكتب الخارجي بنجاح.');
        } catch (DomainException|AuthorizationException $e) {
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'ok'      => false,
                    'message' => $e->getMessage(),
                ], 422);
            }

            return redirect()
                ->back()
                ->with('error', $e->getMessage());
        }
    }

    public function detachShipment(Request $request, OutgoingParcel $outgoingParcel, ShipmentService $shipmentService)
    {
        /** @var Office $office */
        $office = Auth::guard('office')->user();

        if ((int) $outgoingParcel->office_id !== (int) $office->id) {
            abort(403, 'غير مصرح لك بإدارة هذا الطرد.');
        }

        try {
            if (! $outgoingParcel->shipment_id) {
                throw new DomainException('هذا الطرد غير مرتبط بأي شحنة حالياً.');
            }

            $shipment = Shipment::query()->findOrFail($outgoingParcel->shipment_id);
            $updated = $shipmentService->detachParcel($shipment, $outgoingParcel, $office);

            if ($request->expectsJson() || $request->ajax()) {
                $updated = $updated->fresh(self::EAGER_RELATIONS) ?? $updated->load(self::EAGER_RELATIONS);

                return response()
                    ->json([
                        'ok'        => true,
                        'message'   => 'تم إخراج الطرد من الشحنة وإعادته إلى (في الانتظار) بنجاح.',
                        'parcel_id' => $updated->id,
                        'status'    => $updated->status->value,
                        'counts'    => $this->getStatusCounts($office),
                        'parcel'    => $this->formatParcelJson($updated),
                        'card_html' => view('office.outgoing_parcels.partials.parcel-card', ['parcel' => $updated])->render(),
                    ])
                    ->withHeaders(self::NO_CACHE_HEADERS);
            }

            return redirect()
                ->back()
                ->with('success', 'تم إخراج الطرد من الشحنة وإعادته إلى (في الانتظار) بنجاح.');
        } catch (DomainException|AuthorizationException $e) {
            if ($request->expectsJson() || $request->ajax()) {
                return response()
                    ->json([
                        'ok'      => false,
                        'message' => $e->getMessage(),
                    ], 422)
                    ->withHeaders(self::NO_CACHE_HEADERS);
            }

            return redirect()
                ->back()
                ->with('error', $e->getMessage());
        }
    }

    public function cancel(Request $request, OutgoingParcel $outgoingParcel, OutgoingParcelService $service)
    {
        /** @var Office $office */
        $office = Auth::guard('office')->user();

        if ((int) $outgoingParcel->office_id !== (int) $office->id) {
            abort(403, 'غير مصرح لك بإدارة هذا الطرد.');
        }

        try {
            $updated = $service->cancel($outgoingParcel, $office);

            if ($request->expectsJson() || $request->ajax()) {
                $updated = $updated->fresh(self::EAGER_RELATIONS) ?? $updated->load(self::EAGER_RELATIONS);

                return response()
                    ->json([
                        'ok'        => true,
                        'message'   => 'تم إلغاء الطرد الصادر بنجاح.',
                        'parcel_id' => $updated->id,
                        'status'    => $updated->status->value,
                        'counts'    => $this->getStatusCounts($office),
                        'parcel'    => $this->formatParcelJson($updated),
                        'card_html' => view('office.outgoing_parcels.partials.parcel-card', ['parcel' => $updated])->render(),
                    ])
                    ->withHeaders(self::NO_CACHE_HEADERS);
            }

            return redirect()
                ->back()
                ->with('success', 'تم إلغاء الطرد الصادر بنجاح.');
        } catch (DomainException|AuthorizationException $e) {
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'ok'      => false,
                    'message' => $e->getMessage(),
                ], 422);
            }

            return redirect()
                ->back()
                ->with('error', $e->getMessage());
        }
    }

    /**
     * استعلام موحد واحد غير مفلتر لحساب عدادات الحالات للمكتب.
     *
     * @return array{all:int, pending:int, in_transit:int, received:int, delivered:int, cancelled:int}
     */
    private function getStatusCounts(Office $office): array
    {
        $rawCounts = DB::table('outgoing_parcels')
            ->where('office_id', $office->id)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        return [
            'all'        => (int) $rawCounts->sum(),
            'pending'    => (int) ($rawCounts[OutgoingParcelStatus::PENDING->value] ?? 0),
            'in_transit' => (int) ($rawCounts[OutgoingParcelStatus::IN_TRANSIT->value] ?? 0),
            'received'   => (int) ($rawCounts[OutgoingParcelStatus::RECEIVED->value] ?? 0),
            'delivered'  => (int) ($rawCounts[OutgoingParcelStatus::DELIVERED->value] ?? 0),
            'cancelled'  => (int) ($rawCounts[OutgoingParcelStatus::CANCELLED->value] ?? 0),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatParcelJson(OutgoingParcel $parcel): array
    {
        return $this->serializeParcelForOffline($parcel);
    }

    /**
     * بناء ملف هوية المكتب الكامل للطباعة الحرارية أوفلاين (مطابق لقالب السند الرسمي).
     *
     * @return array<string, mixed>
     */
    private function buildOfficePrintProfile(Office $office): array
    {
        $profile = $office->getResolvedProfile();

        return [
            'id'                => (int) $office->id,
            'name'              => (string) $office->name,
            'branch_name'       => (string) ($office->branch_name ?? ''),
            'phone'             => (string) ($profile['dispatch_phone_1'] ?: ($office->whatsapp_sender_phone ?: $office->manager_phone ?? '')),
            'address'           => (string) ($profile['branch_address'] ?? ''),
            'logo_url'          => $profile['logo_url'] ?? null,
            'icon_url'          => $profile['icon_url'] ?? null,
            'primary_color'     => (string) ($profile['primary_color'] ?? \App\Models\OfficeProfile::DEFAULT_PRIMARY_COLOR),
            'secondary_color'   => (string) ($profile['secondary_color'] ?? \App\Models\OfficeProfile::DEFAULT_SECONDARY_COLOR),
            'tagline_primary'   => (string) ($profile['tagline_primary'] ?? \App\Models\OfficeProfile::DEFAULT_TAGLINE_1),
            'tagline_secondary' => (string) ($profile['tagline_secondary'] ?? \App\Models\OfficeProfile::DEFAULT_TAGLINE_2),
            'complaints_phone'  => (string) ($profile['complaints_phone'] ?? ''),
            'dispatch_phone_1'  => (string) ($profile['dispatch_phone_1'] ?? ''),
            'dispatch_phone_2'  => (string) ($profile['dispatch_phone_2'] ?? ''),
            'delivery_phone'    => (string) ($profile['delivery_phone'] ?? ''),
            'receipt_title'     => (string) ($profile['receipt_title'] ?? \App\Models\OfficeProfile::DEFAULT_RECEIPT_TITLE),
            'slogan'            => (string) ($profile['slogan'] ?? \App\Models\OfficeProfile::DEFAULT_SLOGAN),
            'receipt_terms'     => array_values($profile['receipt_terms'] ?? \App\Models\OfficeProfile::DEFAULT_TERMS),
            'footer_text'       => (string) ($profile['footer_text'] ?? \App\Models\OfficeProfile::DEFAULT_FOOTER_TEXT),
        ];
    }

    /**
     * تجهيز قائمة الفروع المرتبطة مع عنوان ورقم تسليم كل فرع للاستخدام أوفلاين عند طباعة السند.
     *
     * @param \Illuminate\Support\Collection<int, Office> $offices
     * @return array<int, array<string, mixed>>
     */
    private function buildDestinationOfficesPayload($offices): array
    {
        return $offices->map(function (Office $dest): array {
            $destProfile = $dest->getResolvedProfile();
            $label = $dest->branch_name ? ($dest->name . ' - ' . $dest->branch_name) : (string) $dest->name;
            $destAddr = trim((string) ($destProfile['branch_address'] ?? ''));
            $deliveryLocation = $destAddr !== ''
                ? (str_contains($destAddr, (string) $dest->name) ? $destAddr : ($dest->name . ' - ' . $destAddr))
                : $label;

            return [
                'id'                => (int) $dest->id,
                'name'              => (string) $dest->name,
                'branch'            => (string) ($dest->branch_name ?? ''),
                'label'             => $label,
                'delivery_location' => $deliveryLocation,
                'delivery_phone'    => (string) ($destProfile['delivery_phone'] ?? ''),
            ];
        })->values()->all();
    }

    /**
     * تسلسل موحد للطرد الصادر يشمل كافة حقول الطباعة الحرارية والمزامنة الأوفلاين.
     *
     * @return array<string, mixed>
     */
    private function serializeParcelForOffline(OutgoingParcel $parcel): array
    {
        $paymentEnum = $parcel->payment_type instanceof OutgoingPaymentType
            ? $parcel->payment_type
            : (OutgoingPaymentType::tryFrom((string) $parcel->payment_type) ?? OutgoingPaymentType::PAID);

        $statusEnum = $parcel->status instanceof OutgoingParcelStatus
            ? $parcel->status
            : (OutgoingParcelStatus::tryFrom((string) $parcel->status) ?? OutgoingParcelStatus::PENDING);

        $destOffice = $parcel->destinationOffice;
        $destinationLabel = $parcel->destinationLabel();
        $deliveryLocation = $destinationLabel ?: ($destOffice?->branch_name ?: '—');
        $deliveryPhone = '';

        if ($destOffice) {
            $destProfile = $destOffice->getResolvedProfile();
            $destAddr = trim((string) ($destProfile['branch_address'] ?? ''));
            if ($destAddr !== '') {
                $deliveryLocation = str_contains($destAddr, (string) $destOffice->name)
                    ? $destAddr
                    : ($destOffice->name . ' - ' . $destAddr);
            }
            $deliveryPhone = (string) ($destProfile['delivery_phone'] ?? '');
        }

        $linked = $parcel->linkedIncomingParcel;
        $linkedStatusValue = $linked?->status instanceof ParcelStatus
            ? $linked->status->value
            : (string) ($linked?->status ?? '');
        $linkedStatusLabel = $statusEnum === OutgoingParcelStatus::RECEIVED
            ? match ($linkedStatusValue) {
                'delivered' => 'تم التسليم للعميل',
                'returned'  => 'مُرتجع',
                default     => 'بالمكتب المستلم',
            }
            : null;

        $shipment = $parcel->shipment;
        $receiptNumber = (string) ($parcel->receipt_number ?? '');
        $globalReceiptCode = (string) ($parcel->global_receipt_code ?: ($parcel->office_id ? "O{$parcel->office_id}-{$receiptNumber}" : $receiptNumber));
        $canEdit = $parcel->linked_incoming_parcel_id === null
            && in_array($statusEnum, [OutgoingParcelStatus::PENDING, OutgoingParcelStatus::IN_TRANSIT], true);

        return [
            'id'                        => (string) $parcel->id,
            'client_uuid'               => $parcel->client_uuid ? strtolower((string) $parcel->client_uuid) : null,
            'office_id'                 => $parcel->office_id !== null ? (int) $parcel->office_id : null,
            'shipment_id'               => $parcel->shipment_id ? (string) $parcel->shipment_id : null,
            'shipment_number'           => $shipment?->shipment_number ? (string) $shipment->shipment_number : null,
            'destination_type'          => $parcel->isExternal() ? 'external' : 'office',
            'destination_office_id'     => $parcel->destination_office_id !== null ? (int) $parcel->destination_office_id : null,
            'external_office_name'      => $parcel->external_office_name ? (string) $parcel->external_office_name : null,
            'destination_label'         => $destinationLabel,
            'is_external'               => $parcel->isExternal(),
            'delivery_location'         => $deliveryLocation,
            'delivery_phone'            => $deliveryPhone,
            'sender_name'               => (string) ($parcel->sender_name ?? ''),
            'sender_phone'              => (string) ($parcel->sender_phone ?? ''),
            'recipient_name'            => (string) ($parcel->recipient_name ?? ''),
            'recipient_phone'           => (string) ($parcel->recipient_phone ?? ''),
            'package_type'              => (string) ($parcel->package_type ?? 'طرد'),
            'receipt_number'            => $receiptNumber,
            'global_receipt_code'       => $globalReceiptCode,
            'offline_printed_number'    => $parcel->offline_printed_number !== null ? (int) $parcel->offline_printed_number : null,
            'cod_amount'                => (float) ($parcel->cod_amount ?? 0),
            'payment_type'              => $paymentEnum->value,
            'payment_label'             => $paymentEnum->label(),
            'notes'                     => $parcel->notes !== null ? (string) $parcel->notes : '',
            'status'                    => $statusEnum->value,
            'status_label'              => $statusEnum->label(),
            'badge_class'               => $statusEnum->badgeClass(),
            'card_border_class'         => $statusEnum->cardBorderClass(),
            'linked_incoming_parcel_id' => $parcel->linked_incoming_parcel_id ? (string) $parcel->linked_incoming_parcel_id : null,
            'linked_status_value'       => $linkedStatusValue ?: null,
            'linked_status_label'       => $linkedStatusLabel,
            'can_edit'                  => $canEdit,
            'dispatched_at'             => $parcel->dispatched_at?->toIso8601String(),
            'received_at'               => $parcel->received_at?->toIso8601String(),
            'cancelled_at'              => $parcel->cancelled_at?->toIso8601String(),
            'created_at'                => $parcel->created_at?->toIso8601String(),
            'receipt_url'               => route('office.outgoing-parcels.receipt', $parcel),
            'update_url'                => route('office.outgoing-parcels.update', $parcel),
            'cancel_url'                => route('office.outgoing-parcels.cancel', $parcel),
            'deliver_url'               => route('office.outgoing-parcels.deliver-external', $parcel),
            'detach_url'                => route('office.outgoing-parcels.detach-shipment', $parcel),
            'shipment_url'              => $parcel->shipment_id ? route('office.shipments.sent.show', $parcel->shipment_id) : null,
            'sync_status'               => 'synced',
        ];
    }

    /**
     * توحيد الأرقام المشرقية وصيغ الهواتف لعناصر طابور المزامنة.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function normalizeSyncParcelInput(array $input): array
    {
        $eastern = ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩', '۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];
        $western = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9', '0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];

        $normDigits = static fn (?string $val): string => str_replace($eastern, $western, trim((string) ($val ?? '')));
        $normPhone = static function (?string $phone) use ($normDigits): string {
            $digits = preg_replace('/\D+/', '', $normDigits($phone)) ?? '';
            if (strlen($digits) === 12 && str_starts_with($digits, '9677')) {
                $digits = substr($digits, 3);
            } elseif (strlen($digits) === 14 && str_starts_with($digits, '009677')) {
                $digits = substr($digits, 5);
            }

            return $digits;
        };

        $rawUuid = trim((string) ($input['client_uuid'] ?? ''));
        $rawReceipt = isset($input['receipt_number']) && $input['receipt_number'] !== ''
            ? ltrim($normDigits((string) $input['receipt_number']), '#')
            : null;
        $rawCod = isset($input['cod_amount']) && $input['cod_amount'] !== ''
            ? $normDigits((string) $input['cod_amount'])
            : null;
        $destType = ($input['destination_type'] ?? '') !== ''
            ? (string) $input['destination_type']
            : (! empty($input['destination_office_id']) ? 'office' : 'external');

        return [
            'client_uuid'           => $rawUuid !== '' ? strtolower($rawUuid) : null,
            'receipt_number'        => ($rawReceipt !== null && $rawReceipt !== '') ? $rawReceipt : null,
            'destination_type'      => $destType,
            'destination_office_id' => isset($input['destination_office_id']) && $input['destination_office_id'] !== '' ? (int) $input['destination_office_id'] : null,
            'external_office_name'  => isset($input['external_office_name']) ? trim((string) $input['external_office_name']) : null,
            'sender_name'           => trim((string) ($input['sender_name'] ?? '')),
            'sender_phone'          => $normPhone($input['sender_phone'] ?? ''),
            'recipient_name'        => isset($input['recipient_name']) ? trim((string) $input['recipient_name']) : null,
            'recipient_phone'       => $normPhone($input['recipient_phone'] ?? ''),
            'package_type'          => trim((string) ($input['package_type'] ?? '')),
            'cod_amount'            => $rawCod,
            'payment_type'          => (string) ($input['payment_type'] ?? ''),
            'notes'                 => isset($input['notes']) ? trim((string) $input['notes']) : null,
        ];
    }
}
