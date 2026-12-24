<?php

namespace App\Http\Controllers\Office;

use App\Enums\ParcelStatus;
use App\Http\Controllers\Controller;
use App\Models\Parcel;
use App\Services\HttpSmsService;
use App\Services\ParcelArrivalNotificationService;
use App\Services\WhatsAppMessageComposer;
use App\Services\WhatsAppQueueScheduler;
use App\Services\WhatsAppService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Carbon\Carbon;

class ParcelController extends Controller
{
    public function index()
    {
        $office = Auth::guard('office')->user();
        return view('office.parcels.index', compact('office'));
    }

    public function getParcelsData()
    {
        $officeId = Auth::guard('office')->id();
        $todayDate = today()->toDateString();

        $parcels = Parcel::where('office_id', $officeId)
            ->orderByRaw(
                "CASE WHEN status = 'in_office' AND DATE(created_at) = ? AND sms_status IN ('failed_balance', 'failed') THEN 0 ELSE 1 END ASC",
                [$todayDate]
            )
            ->latest('created_at')
            ->take(500)
            ->get();

        return response()->json($parcels);
    }

    /**
     * استقبال طابور التعديلات من الواجهة (أونلاين/أوفلاين) وتطبيقها بالترتيب.
     * أي انتقال غير مسموح (مثل: تم التسليم → مرتجع) يُرفض ويُعاد معرّفه في rejected.
     */
    public function syncUpdates(Request $request)
    {
        $updates = collect($request->input('updates', []))
            ->filter(fn ($item) => is_array($item) && ! empty($item['id']) && ! empty($item['status']));

        $parcels = Parcel::where('office_id', Auth::guard('office')->id())
            ->whereIn('id', $updates->pluck('id')->unique())
            ->get()
            ->keyBy('id');

        $synced = 0;
        $rejected = [];
        $deliveredParcels = [];

        foreach ($updates as $item) {
            $parcel = $parcels->get($item['id']);
            $status = ParcelStatus::tryFrom($item['status']);

            if ($parcel && $status) {
                $previousStatus = $parcel->status;
                if ($parcel->transitionTo($status, $this->parseDate($item['delivered_at'] ?? null))) {
                    $synced++;
                    // رصد الطرود التي تم تسليمها حديثاً لتسليم إشعاراتها
                    if ($status === ParcelStatus::Delivered && $previousStatus !== ParcelStatus::Delivered) {
                        $deliveredParcels[] = $parcel;
                    }
                } else {
                    $rejected[] = $item['id'];
                }
            } else {
                $rejected[] = $item['id'] ?? null;
            }
        }

        // إرسال إشعارات التسليم بشكل غير متزامن بعد استجابة السيرفر لحماية أداء الـ PWA وسرعة الاستجابة
        if (! empty($deliveredParcels)) {
            dispatch(function () use ($deliveredParcels) {
                $deliveryService = app(\App\Services\DeliveryNotificationService::class);
                foreach ($deliveredParcels as $deliveredParcel) {
                    $deliveryService->sendDeliveryNotification($deliveredParcel);
                }
            })->afterResponse();
        }

        return response()->json([
            'status'   => 'synced',
            'count'    => $synced,
            'rejected' => array_values(array_unique($rejected)),
        ]);
    }

    private function parseDate(mixed $value): ?Carbon
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->setTimezone(config('app.timezone', 'UTC'));
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * إعادة إرسال إشعار SMS للمستلم (مخصص للطرود المتواجدة في المكتب فقط عبر httpSMS).
     */
    public function resendSms(Parcel $parcel, HttpSmsService $smsService)
    {
        $office = Auth::guard('office')->user();

        // التحقق من تبعية الطرد لنفس المكتب
        if ($parcel->office_id !== $office->id) {
            return response()->json([
                'success' => false,
                'message' => 'غير مصرح لك بإدارة هذا الطرد.'
            ], 403);
        }

        // التحقق من أن حالة الطرد هي في المكتب فقط
        if ($parcel->status !== ParcelStatus::InOffice) {
            return response()->json([
                'success' => false,
                'message' => 'يمكن إعادة إرسال رسائل SMS للطرود المتواجدة بالمكتب فقط.'
            ], 422);
        }

        // عند طلب إعادة إرسال يدوية، نمسح قفل نفاد الرصيد المؤقت للسماح بالمحاولة (وإن كانت الباقة لا تزال منتهية سيعيدها الويب هوك فوراً)
        Cache::forget("sms_out_of_balance_office_{$office->id}");
        Cache::forget("sms_108_streak_office_{$office->id}");

        // وضع تيار SMS المحلي: نضبط الحالة pending ونعيد كائن local_sms ليُرسلها الـ PWA محلياً
        if ($office->hasLocalSmsConfigured()) {
            $parcel->update([
                'sms_status'         => 'pending',
                'sms_failure_reason' => null,
            ]);

            return response()->json([
                'success'    => true,
                'sms_status' => 'pending',
                'message'    => 'جاري إرسال رسالة الـ SMS عبر تطبيق تيار SMS المحلي...',
                'local_sms'  => ParcelArrivalNotificationService::buildLocalSmsPayload($parcel, $office, true),
            ]);
        }

        // التحقق من وجود إعدادات httpSMS للمكتب
        if (empty($office->httpsms_api_key) || empty($office->httpsms_from_phone)) {
            return response()->json([
                'success' => false,
                'message' => 'بيانات بوابة الرسائل (httpSMS) غير مكتملة في إعدادات المكتب.'
            ], 422);
        }

        $smsBody = ParcelArrivalNotificationService::composeArrivalSmsBody($parcel, $office);

        // إرسال الرسالة عبر خدمة SMS المستقلة
        $result = $smsService->send(
            $parcel->recipient_phone,
            $smsBody,
            $office->httpsms_api_key,
            $office->httpsms_from_phone
        );

        if (!empty($result['success']) || (is_bool($result) && $result)) {
            $parcel->update([
                'sms_status'         => 'sent',
                'sms_failure_reason' => null,
            ]);

            return response()->json([
                'success'    => true,
                'sms_status' => 'sent',
                'message'    => 'تم إعادة إرسال رسالة الـ SMS للمستلم بنجاح.'
            ]);
        }

        $failureReason = 'تعذر الاتصال بخدمة الرسائل مؤقتاً. يرجى إعادة المحاولة بعد قليل، أو إرسال الرسالة يدوياً.';
        $parcel->update([
            'sms_status'         => 'failed',
            'sms_failure_reason' => $failureReason,
        ]);

        return response()->json([
            'success' => false,
            'message' => $failureReason
        ], 500);
    }

    /**
     * تحديث حالة رسالة الـ SMS إلى مرسلة (sent) عند الإرسال اليدوي من جوال المكتب في حالات الطوارئ التقنية.
     */
    public function markManualSms(Parcel $parcel)
    {
        $office = Auth::guard('office')->user();

        if (!$office || $parcel->office_id !== $office->id) {
            return response()->json([
                'success' => false,
                'message' => 'غير مصرح لك بإدارة هذا الطرد.'
            ], 403);
        }

        if ($parcel->sms_status !== 'delivered') {
            $parcel->update([
                'sms_status'         => 'sent',
                'sms_failure_reason' => null,
            ]);
        }

        Log::info("📲 [MANUAL SMS] Parcel ID [{$parcel->id}] marked as sent manually via office mobile (Office ID: {$office->id}, Recipient: {$parcel->recipient_phone}).");

        return response()->json([
            'success'    => true,
            'sms_status' => $parcel->sms_status,
            'message'    => 'تم تحديث حالة الرسالة إلى مرسلة عبر جوال المكتب.'
        ]);
    }

    /**
     * إعادة / إرسال إشعار WhatsApp للمستلم (مخصص للطرود المتواجدة في المكتب فقط عبر WhatsAppService).
     */
    public function resendWhatsapp(Request $request, Parcel $parcel, WhatsAppService $whatsAppService)
    {
        $office = Auth::guard('office')->user();

        // تحرير قفل الجلسة فوراً حتى لا تتجمد أي نقرات أو طلبات متزامنة أخرى في متصفح الكمبيوتر أثناء انتظار بوابة الواتساب
        if ($request->hasSession()) {
            $request->session()->save();
        }

        // 1. التحقق من تبعية الطرد لنفس المكتب
        if ($parcel->office_id !== $office->id) {
            return response()->json([
                'success' => false,
                'message' => 'غير مصرح لك بإدارة هذا الطرد.'
            ], 403);
        }

        // 2. التحقق من أن حالة الطرد هي في المكتب فقط
        if ($parcel->status !== ParcelStatus::InOffice) {
            return response()->json([
                'success' => false,
                'message' => 'يمكن إرسال رسائل الواتساب للطرود المتواجدة بالمكتب فقط.'
            ], 422);
        }

        // 3. التحقق من كاش الاتصال: إذا كانت الخدمة مسجلة كـ offline في الكاش نرجع فوراً لتوفير الوقت
        $cacheKey = 'whatsapp_status_office_' . $office->id;
        $cacheStatus = Cache::get($cacheKey);
        if ($cacheStatus === 'offline') {
            return response()->json([
                'success' => false,
                'offline' => true,
                'message' => 'خدمة WhatsApp غير متصلة حالياً (حسب الكاش). يمكنك المراسلة المباشرة عبر الرابط.'
            ], 503);
        }

        // 4. تهيئة خدمة الواتساب للمكتب الحالي بمهلة سريعة للاستجابة التفاعلية
        $wa = $whatsAppService->forOffice($office)->withConfig(['timeout' => 6]);

        if (!$wa->isConfigured()) {
            return response()->json([
                'success' => false,
                'offline' => true,
                'message' => 'بيانات بوابة الواتساب غير مكتملة في إعدادات المكتب (الرابط أو مفتاح الـ API غير معرّف).'
            ], 422);
        }

        // 5. إرسال إشعار الوصول المحمي بـ Spintax (مع الصورة إذا كانت الميزة مفعّلة للمكتب والملف موجود، أو Fallback نصي تلقائي)
        try {
            // تأخير خفيف (0.3 - 0.7 ثانية) للإرسال اليدوي الفردي لضمان استجابة سريعة جداً للموظف على الكمبيوتر بدلاً من انتظار 4-9 ثوانٍ
            $result = ParcelArrivalNotificationService::dispatchArrivalWhatsApp(
                $parcel,
                $office,
                $wa,
                app(WhatsAppMessageComposer::class),
                random_int(300, 700)
            );

            if (!empty($result['success'])) {
                Cache::put($cacheKey, 'online', now()->addMinutes(15));
                $parcel->forceFill([
                    'whatsapp_status'  => 'sent',
                    'whatsapp_sent_at' => now(),
                ])->save();

                return response()->json([
                    'success' => true,
                    'message' => 'تم إرسال إشعار الواتساب للمستلم بنجاح.'
                ]);
            }

            $errMsg = (string) ($result['message'] ?? 'خطأ في خادم الواتساب');
            $statusCode = (int) ($result['status'] ?? 500);
            if (ParcelArrivalNotificationService::isWhatsAppDisconnectError($result) || $statusCode === 0 || $statusCode >= 500) {
                Cache::put($cacheKey, 'offline', now()->addSeconds(90));
            }

            return response()->json([
                'success' => false,
                'offline' => true,
                'message' => 'تعذر إرسال رسالة الواتساب: ' . $errMsg
            ], 500);
        } catch (\Throwable $e) {
            Cache::put($cacheKey, 'offline', now()->addSeconds(90));
            Log::error("resendWhatsapp Error for parcel #{$parcel->id}: " . $e->getMessage());
            return response()->json([
                'success' => false,
                'offline' => true,
                'message' => 'حدث خطأ أثناء إرسال الواتساب: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * إدراج وإرسال دفعة طرود سريعة من خلال الكشف السريع للـ SMS.
     */
    public function quickSendSms(Request $request, HttpSmsService $smsService, WhatsAppService $whatsAppService)
    {
        $office = Auth::guard('office')->user();

        if (!$office) {
            return response()->json([
                'success' => false,
                'message' => 'غير مصرح بالوصول، يرجى تسجيل الدخول مجدداً.'
            ], 401);
        }

        $items   = $request->input('items', []);
        $channel = $request->input('channel', 'sms'); // 'sms', 'whatsapp', 'both'

        if (empty($items) || !is_array($items)) {
            return response()->json([
                'success' => false,
                'message' => 'لم يتم استلام أي بيانات صالحة للإرسال.'
            ], 422);
        }

        if (count($items) > 15) {
            return response()->json([
                'success' => false,
                'message' => 'الحد الأقصى المسموح به هو 15 طرداً لكل إرسالية لضمان سرعة واستقرار الإرسال.'
            ], 422);
        }

        // تمديد مهلة تنفيذ السكربت لتفادي timeout بسبب الـ sleep أثناء إرسال دفعات كبيرة
        set_time_limit(300);

        $createdParcels        = [];
        $localSmsQueue         = [];
        $smsSuccessCount       = 0;
        $smsFailedCount        = 0;
        $whatsappQueuedCount   = 0;

        // تجهيز قوالب الرسائل وحالة المزود
        $usesLocalSms = $office->hasLocalSmsConfigured();
        $hasSmsGatewayConfigured = !empty($office->httpsms_api_key) && !empty($office->httpsms_from_phone);
        $isSmsOutOfBalance = Cache::has("sms_out_of_balance_office_{$office->id}");

        $waScheduler = app(WhatsAppQueueScheduler::class);
        $hasCodFeature = $office->hasFeature('parcel_cod_amount');
        $hasRegionFeature = $office->hasFeature('parcel_source_region');
        $hasSlotFeature = $office->hasFeature('parcel_slot_number');

        foreach ($items as $item) {
            $phone = trim($item['phone'] ?? '');
            $desc  = trim($item['description'] ?? 'طرد');

            if (empty($phone)) {
                continue;
            }

            $codAmount = null;
            if ($hasCodFeature && isset($item['cod_amount']) && $item['cod_amount'] !== null && $item['cod_amount'] !== '') {
                $val = floatval($item['cod_amount']);
                $codAmount = $val > 0 ? $val : null;
            }

            $sourceRegion = null;
            if ($hasRegionFeature) {
                $rawRegion = trim(strip_tags((string) ($item['source_region'] ?? '')));
                $sourceRegion = $rawRegion !== '' ? mb_substr($rawRegion, 0, 100) : null;
            }

            $slotNumber = null;
            if ($hasSlotFeature) {
                $rawSlot = trim($this->normalizeEasternDigits(strip_tags((string) ($item['slot_number'] ?? ''))));
                $slotNumber = $rawSlot !== '' ? mb_substr($rawSlot, 0, 50) : null;
            }

            // 1. إنشاء الطرد في قاعدة البيانات
            try {
                $parcel = Parcel::create([
                    'office_id'          => $office->id,
                    'recipient_phone'    => $phone,
                    'package_type'       => $desc ?: 'طرد',
                    'cod_amount'         => $codAmount,
                    'source_region'      => $sourceRegion,
                    'slot_number'        => $slotNumber,
                    'status'             => defined(ParcelStatus::class . '::InOffice') 
                                            ? ParcelStatus::InOffice 
                                            : 'in_office',
                    'sms_status'         => (in_array($channel, ['sms', 'both']) && $isSmsOutOfBalance) ? 'failed_balance' : null,
                    'sms_failure_reason' => (in_array($channel, ['sms', 'both']) && $isSmsOutOfBalance) ? 'انتهت باقة الرسائل أو نفد الرصيد في شريحة المكتب. يرجى شحن الباقة ثم الضغط على زر (إعادة إرسال).' : null,
                ]);

                $createdParcels[] = $parcel;
            } catch (\Throwable $e) {
                Log::error("Quick Send - فشل حفظ الطرد في قاعدة البيانات: " . $e->getMessage(), [
                    'phone' => $phone,
                    'desc'  => $desc
                ]);
                continue;
            }

            // 2. إرسال رسالة SMS عبر البوابة
            if (in_array($channel, ['sms', 'both'])) {
                if ($isSmsOutOfBalance) {
                    $smsFailedCount++;
                    $parcel->update([
                        'sms_status'         => 'failed_balance',
                        'sms_failure_reason' => 'انتهت باقة الرسائل أو نفد الرصيد في شريحة المكتب. يرجى شحن الباقة ثم الضغط على زر (إعادة إرسال).',
                    ]);
                } elseif ($usesLocalSms) {
                    $parcel->update([
                        'sms_status'         => 'pending',
                        'sms_failure_reason' => null,
                    ]);
                    $localSmsQueue[] = ParcelArrivalNotificationService::buildLocalSmsPayload($parcel, $office, false);
                } elseif ($hasSmsGatewayConfigured) {
                    $smsBody = ParcelArrivalNotificationService::composeArrivalSmsBody($parcel, $office);

                    try {
                        $result = $smsService->send(
                            $parcel->recipient_phone,
                            $smsBody,
                            $office->httpsms_api_key,
                            $office->httpsms_from_phone
                        );

                        if (!empty($result['success']) || (is_bool($result) && $result)) {
                            $parcel->update([
                                'sms_status'         => 'pending',
                                'sms_failure_reason' => null,
                            ]);
                            $smsSuccessCount++;
                        } else {
                            $smsFailedCount++;
                            $parcel->update([
                                'sms_status'         => 'failed',
                                'sms_failure_reason' => 'تعذر الاتصال بخدمة الرسائل مؤقتاً. يرجى إعادة المحاولة بعد قليل، أو إرسال الرسالة يدوياً.',
                            ]);
                            Log::warning("Quick Send - SMS لم تؤكد نجاح الإرسال للرقم: {$parcel->recipient_phone}");
                        }
                    } catch (\Throwable $e) {
                        $smsFailedCount++;
                        $parcel->update([
                            'sms_status'         => 'failed',
                            'sms_failure_reason' => 'تعذر الاتصال بخدمة الرسائل مؤقتاً. يرجى إعادة المحاولة بعد قليل، أو إرسال الرسالة يدوياً.',
                        ]);
                        Log::error("Quick Send - خطأ أثناء إرسال SMS للرقم {$parcel->recipient_phone}: " . $e->getMessage());
                    }

                    sleep(1);
                }
            }

            // 3. جدولة إشعار الواتساب في الطابور الذكي (لا إرسال فوري لحماية رقم المكتب من الحظر)
            $waQueue = $waScheduler->scheduleForParcel(
                $parcel,
                $office,
                in_array($channel, ['whatsapp', 'both'], true)
            );
            if ($waQueue['queued']) {
                $whatsappQueuedCount++;
            }
        }

        $totalSaved = count($createdParcels);

        $responsePayload = [
            'success'            => true,
            'count'              => $totalSaved,
            'sms_sent'           => $smsSuccessCount,
            'sms_failed'         => $smsFailedCount,
            'sms_out_of_balance' => (bool) $isSmsOutOfBalance,
            'sms_status_data'    => $isSmsOutOfBalance ? Cache::get("sms_out_of_balance_office_{$office->id}") : null,
            'whatsapp_sent'      => 0,
            'whatsapp_failed'    => 0,
            'whatsapp_queued'    => $whatsappQueuedCount,
            'message'            => "تم تسجيل {$totalSaved} طرد بنجاح (SMS: {$smsSuccessCount} ، واتساب مجدول: {$whatsappQueuedCount}).",
            'parcels'            => $createdParcels,
        ];

        if ($usesLocalSms) {
            $responsePayload['local_sms_queue'] = $localSmsQueue;
        }

        return response()->json($responsePayload);
    }

    /**
     * إرسال فردي فوري لطرد واحد (Streaming Dispatch).
     * يُستقبل من الواجهة بشكل غير متزامن لكل طرد على حدة بدون أي تأخير.
     */
    public function quickSendSingle(Request $request, HttpSmsService $smsService, WhatsAppService $whatsAppService)
    {
        $office = Auth::guard('office')->user();

        if (!$office) {
            return response()->json([
                'success' => false,
                'message' => 'غير مصرح بالوصول، يرجى تسجيل الدخول مجدداً.'
            ], 401);
        }

        // التحقق من معرّف المزامنة (client_uuid) لمنع تكرار الطرد أو الصورة عند إعادة المزامنة
        $rawClientUuid = $request->input('client_uuid');
        if ($rawClientUuid !== null && trim((string) $rawClientUuid) !== '') {
            $request->validate([
                'client_uuid' => ['nullable', 'uuid'],
            ], [
                'client_uuid.uuid' => 'معرّف المزامنة (client_uuid) غير صالح.',
            ]);
        }
        $clientUuid = ($rawClientUuid !== null && trim((string) $rawClientUuid) !== '')
            ? strtolower(trim((string) $rawClientUuid))
            : null;

        if ($clientUuid !== null) {
            $existingParcel = Parcel::where('office_id', $office->id)
                ->where('client_uuid', $clientUuid)
                ->first();

            if ($existingParcel) {
                return $this->buildIdempotentSingleResponse($existingParcel, $office);
            }

            if (Parcel::where('client_uuid', $clientUuid)->exists()) {
                return response()->json([
                    'success' => false,
                    'message' => 'معرّف المزامنة (client_uuid) مستخدم مسبقاً.',
                ], 422);
            }
        }

        $phone         = trim($this->normalizeEasternDigits($request->input('phone', '')));
        $desc          = trim($request->input('description', 'طرد'));
        $recipientName = trim((string) $request->input('recipient_name', '')) ?: null;
        $channel       = $request->input('channel', 'sms'); // 'sms', 'whatsapp', 'both'

        // التحقق من صحة رقم الهاتف اليمني (9 أرقام يبدأ بـ 7)
        if (!preg_match('/^7[01378]\d{7}$/', $phone)) {
            return response()->json([
                'success' => false,
                'message' => 'رقم الهاتف غير صالح. يجب أن يبدأ بـ 7 ويتكون من 9 أرقام.'
            ], 422);
        }

        // التحقق من ميزة المبلغ المطلوب عند التسليم من الكاش
        $codAmount = null;
        if ($office->hasFeature('parcel_cod_amount')) {
            $rawCod = $request->input('cod_amount');
            if ($rawCod !== null && $rawCod !== '') {
                $validatedCod = $request->validate([
                    'cod_amount' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
                ], [
                    'cod_amount.numeric' => 'المبلغ المطلوب يجب أن يكون رقماً صالحاً.',
                    'cod_amount.min'     => 'المبلغ المطلوب يجب ألا يقل عن صفر.',
                    'cod_amount.max'     => 'المبلغ المطلوب يجب ألا يتجاوز 99,999,999.',
                ]);
                $val = floatval($validatedCod['cod_amount'] ?? 0);
                $codAmount = $val > 0 ? $val : null;
            }
        }

        // التحقق من ميزة منطقة قدوم الطرد من الكاش
        $sourceRegion = null;
        if ($office->hasFeature('parcel_source_region')) {
            $rawRegion = trim(strip_tags((string) $request->input('source_region', '')));
            $sourceRegion = $rawRegion !== '' ? mb_substr($rawRegion, 0, 100) : null;
        }

        // التحقق من ميزة رقم الخانة (الرف) من الكاش
        $slotNumber = null;
        if ($office->hasFeature('parcel_slot_number')) {
            $rawSlot = trim($this->normalizeEasternDigits(strip_tags((string) $request->input('slot_number', ''))));
            $slotNumber = $rawSlot !== '' ? mb_substr($rawSlot, 0, 50) : null;
        }

        // حفظ صورة الطرد في مجلد معزول للمكتب فقط إذا كانت ميزة parcel_photo مفعّلة للمكتب (وتجاهلها تماماً دون خطأ إذا كانت مغلقة)
        $photoPath = null;
        $hasIncomingPhoto = $request->files->has('photo')
            || ($request->has('photo') && $request->input('photo') !== null && $request->input('photo') !== '');
        if ($office->hasFeature('parcel_photo') && $hasIncomingPhoto) {
            $request->validate([
                'photo' => ['nullable', 'file', 'mimetypes:image/jpeg,image/webp,image/png', 'max:1024'],
            ], [
                'photo.file'      => 'ملف صورة الطرد غير صالح.',
                'photo.mimetypes' => 'صيغة صورة الطرد يجب أن تكون JPEG أو WebP أو PNG فقط.',
                'photo.max'       => 'حجم صورة الطرد يجب ألا يتجاوز 1 ميجابايت.',
            ]);

            $uploadedPhoto = $request->file('photo');
            if ($uploadedPhoto !== null) {
                $mime = strtolower((string) $uploadedPhoto->getMimeType());
                $ext = match ($mime) {
                    'image/webp' => 'webp',
                    'image/png'  => 'png',
                    default      => 'jpg',
                };
                $directory = sprintf('parcels/office_%d/%s', $office->id, now()->format('Y-m'));
                $filename  = (string) Str::uuid() . '.' . $ext;
                $stored    = $uploadedPhoto->storeAs($directory, $filename, 'public');
                $photoPath = $stored !== false ? $stored : null;
            }
        }

        $alreadySentLocally = $request->boolean('already_sent_locally');
        $rawProviderMsgId = trim((string) $request->input('sms_provider_message_id', ''));
        $providerMessageId = $rawProviderMsgId !== '' ? mb_substr($rawProviderMsgId, 0, 100) : null;

        // 1. إنشاء الطرد في قاعدة البيانات
        try {
            $parcel = Parcel::create([
                'client_uuid'             => $clientUuid,
                'office_id'               => $office->id,
                'recipient_name'          => $recipientName,
                'recipient_phone'         => $phone,
                'package_type'            => $desc ?: 'طرد',
                'photo_path'              => $photoPath,
                'cod_amount'              => $codAmount,
                'source_region'           => $sourceRegion,
                'slot_number'             => $slotNumber,
                'status'                  => defined(ParcelStatus::class . '::InOffice')
                                                ? ParcelStatus::InOffice
                                                : 'in_office',
                'sms_status'              => $alreadySentLocally ? 'sent' : null,
                'sms_failure_reason'      => null,
                'sms_provider_message_id' => $alreadySentLocally ? $providerMessageId : null,
            ]);
        } catch (UniqueConstraintViolationException $e) {
            if ($photoPath !== null) {
                Storage::disk('public')->delete($photoPath);
            }
            if ($clientUuid !== null) {
                $raceParcel = Parcel::where('office_id', $office->id)
                    ->where('client_uuid', $clientUuid)
                    ->first();
                if ($raceParcel) {
                    return $this->buildIdempotentSingleResponse($raceParcel, $office);
                }
            }
            return response()->json([
                'success' => false,
                'message' => 'تعذر حفظ الطرد بسبب تكرار معرّف المزامنة.'
            ], 422);
        } catch (\Throwable $e) {
            if ($photoPath !== null) {
                Storage::disk('public')->delete($photoPath);
            }
            Log::error("QuickSendSingle - فشل حفظ الطرد: " . $e->getMessage(), [
                'phone' => $phone,
                'desc'  => $desc
            ]);
            return response()->json([
                'success' => false,
                'message' => 'تعذر حفظ الطرد في قاعدة البيانات.'
            ], 500);
        }

        // 2 & 3. إرسال إشعار الـ SMS وجدولة إشعار الواتساب عبر الخدمة الموحدة
        // إذا أُرسلت الرسالة مسبقاً محلياً أثناء الأوفلاين (already_sent_locally = true)، نتخطى إرسال الـ SMS تماماً لمنع التكرار
        $effectiveChannel = $alreadySentLocally
            ? (in_array($channel, ['whatsapp', 'both'], true) ? 'whatsapp' : 'none')
            : $channel;

        $notificationResult = app(ParcelArrivalNotificationService::class)->notifyArrival(
            $parcel,
            $office,
            $effectiveChannel,
            $smsService
        );

        $isSmsOutOfBalance = $alreadySentLocally ? false : $notificationResult['sms_out_of_balance'];
        $smsSent           = $alreadySentLocally ? true : $notificationResult['sms_sent'];
        $whatsappSent      = $notificationResult['whatsapp_sent'];
        $whatsappQueued    = $notificationResult['whatsapp_queued'];

        $sentChannels = [];
        if ($smsSent) $sentChannels[] = 'SMS';

        $feedbackMsg = !empty($sentChannels)
            ? 'تم تسجيل الطرد وإرسال (' . implode(' + ', $sentChannels) . ') بنجاح.'
            : 'تم تسجيل الطرد بنجاح.';

        if ($whatsappQueued) {
            $feedbackMsg .= ' وتمت جدولة إشعار الواتساب.';
        }

        $singleResponse = [
            'success'               => true,
            'sms_sent'              => $smsSent,
            'sms_out_of_balance'    => (bool) $isSmsOutOfBalance,
            'sms_status_data'       => $isSmsOutOfBalance ? Cache::get("sms_out_of_balance_office_{$office->id}") : null,
            'whatsapp_sent'         => $whatsappSent,
            'whatsapp_queued'       => $whatsappQueued,
            'whatsapp_scheduled_at' => $notificationResult['whatsapp_scheduled_at']?->toIso8601String(),
            'message'               => $feedbackMsg,
            'parcel'                => $parcel->fresh() ?? $parcel,
        ];

        if (! empty($notificationResult['local_sms'])) {
            $singleResponse['local_sms'] = $notificationResult['local_sms'];
        }

        return response()->json($singleResponse);
    }

    /**
     * بناء رد نجاح متطابق (Idempotent) عند إعادة إرسال نفس client_uuid لنفس المكتب دون تكرار الطرد أو الإشعار.
     */
    private function buildIdempotentSingleResponse(Parcel $existingParcel, $office)
    {
        $isSmsOutOfBalance = Cache::has("sms_out_of_balance_office_{$office->id}");

        return response()->json([
            'success'               => true,
            'idempotent'            => true,
            'sms_sent'              => in_array($existingParcel->sms_status, ['sent', 'delivered'], true),
            'sms_out_of_balance'    => (bool) $isSmsOutOfBalance,
            'sms_status_data'       => $isSmsOutOfBalance ? Cache::get("sms_out_of_balance_office_{$office->id}") : null,
            'whatsapp_sent'         => $existingParcel->whatsapp_status === 'sent',
            'whatsapp_queued'       => $existingParcel->whatsapp_status === 'pending',
            'whatsapp_scheduled_at' => $existingParcel->whatsapp_scheduled_at?->toIso8601String(),
            'message'               => 'تم تسجيل الطرد مسبقاً.',
            'parcel'                => $existingParcel,
        ]);
    }

    /**
     * حفظ طرد جديد (نقطة دخول قياسية للمكتب).
     */
    public function store(Request $request, HttpSmsService $smsService, WhatsAppService $whatsAppService)
    {
        return $this->quickSendSingle($request, $smsService, $whatsAppService);
    }

    /**
     * تعديل بيانات طرد مستلم (مسموح فقط عندما تكون حالته «في المكتب» in_office).
     */
    public function update(Request $request, Parcel $parcel)
    {
        $office = Auth::guard('office')->user();

        if (!$office || (int) $parcel->office_id !== (int) $office->id) {
            return response()->json([
                'success' => false,
                'message' => 'غير مصرح لك بتعديل هذا الطرد.',
            ], 403);
        }

        if ($parcel->status !== ParcelStatus::InOffice) {
            return response()->json([
                'success' => false,
                'message' => 'لا يمكن تعديل الطرد إلا عندما تكون حالته «في المكتب» فقط.',
            ], 422);
        }

        $rawPhone = $this->normalizeEasternDigits((string) $request->input('recipient_phone', ''));
        $cleanPhone = preg_replace('/[^\d]/', '', $rawPhone);
        if (str_starts_with($cleanPhone, '00967')) {
            $cleanPhone = substr($cleanPhone, 5);
        } elseif (str_starts_with($cleanPhone, '967') && strlen($cleanPhone) === 12) {
            $cleanPhone = substr($cleanPhone, 3);
        } elseif (str_starts_with($cleanPhone, '0') && strlen($cleanPhone) === 10) {
            $cleanPhone = substr($cleanPhone, 1);
        }

        if (!preg_match('/^7[01378]\d{7}$/', $cleanPhone)) {
            return response()->json([
                'success' => false,
                'message' => 'رقم هاتف المستلم غير صالح. يجب أن يبدأ بـ 7 ويتكون من 9 أرقام.',
            ], 422);
        }

        $packageType = trim(strip_tags((string) $request->input('package_type', '')));
        if ($packageType === '') {
            return response()->json([
                'success' => false,
                'message' => 'يرجى إدخال نوع الطرد.',
            ], 422);
        }

        $recipientName = trim(strip_tags((string) $request->input('recipient_name', '')));
        $receiptNumber = trim($this->normalizeEasternDigits(strip_tags((string) $request->input('receipt_number', ''))));

        $updates = [
            'package_type'    => mb_substr($packageType, 0, 150),
            'recipient_name'  => $recipientName !== '' ? mb_substr($recipientName, 0, 120) : null,
            'recipient_phone' => $cleanPhone,
            'receipt_number'  => $receiptNumber !== '' ? mb_substr($receiptNumber, 0, 50) : null,
        ];

        if ($office->hasFeature('parcel_cod_amount') && $request->has('cod_amount')) {
            $rawCod = $request->input('cod_amount');
            if ($rawCod === null || $rawCod === '') {
                $updates['cod_amount'] = null;
                $updates['payment_type'] = 'prepaid';
            } else {
                $normalizedCod = trim($this->normalizeEasternDigits((string) $rawCod));
                if (!is_numeric($normalizedCod) || (float) $normalizedCod < 0 || (float) $normalizedCod > 99999999) {
                    return response()->json([
                        'success' => false,
                        'message' => 'المبلغ المطلوب يجب أن يكون رقماً صالحاً بين 0 و 99,999,999.',
                    ], 422);
                }
                $codVal = (float) $normalizedCod;
                $updates['cod_amount'] = $codVal > 0 ? $codVal : null;
                $updates['payment_type'] = $codVal > 0 ? 'postpaid' : 'prepaid';
            }
        }

        if ($office->hasFeature('parcel_source_region') && $request->has('source_region')) {
            $rawRegion = trim(strip_tags((string) $request->input('source_region', '')));
            $updates['source_region'] = $rawRegion !== '' ? mb_substr($rawRegion, 0, 100) : null;
        }

        if ($office->hasFeature('parcel_slot_number') && $request->has('slot_number')) {
            $rawSlot = trim($this->normalizeEasternDigits(strip_tags((string) $request->input('slot_number', ''))));
            $updates['slot_number'] = $rawSlot !== '' ? mb_substr($rawSlot, 0, 50) : null;
        }

        $parcel->fill($updates)->save();

        return response()->json([
            'success' => true,
            'message' => 'تم تعديل بيانات الطرد بنجاح.',
            'parcel'  => $parcel->fresh(),
        ]);
    }

    /**
     * تحويل الأرقام المشرقية/الفارسية إلى أرقام إنجليزية.
     */
    private function normalizeEasternDigits(string $str): string
    {
        $eastern = ['٠','١','٢','٣','٤','٥','٦','٧','٨','٩','۰','۱','۲','۳','۴','۵','۶','۷','۸','۹'];
        $western = ['0','1','2','3','4','5','6','7','8','9','0','1','2','3','4','5','6','7','8','9'];
        return str_replace($eastern, $western, $str);
    }

    /**
     * استرجاع حالة بوابة الـ SMS ورصيد الشريحة لدايلوق المكتب.
     */
    public function getSmsGatewayStatus()
    {
        $office = Auth::guard('office')->user();
        if (!$office) {
            return response()->json(['success' => false, 'message' => 'غير مصرح'], 401);
        }

        $outOfBalanceKey = "sms_out_of_balance_office_{$office->id}";
        $isOutOfBalance  = Cache::has($outOfBalanceKey);
        $cacheData       = $isOutOfBalance ? Cache::get($outOfBalanceKey) : null;

        $inOfficeStatus = defined(ParcelStatus::class . '::InOffice') ? ParcelStatus::InOffice : 'in_office';

        $failedTodayCount = Parcel::where('office_id', $office->id)
            ->where('status', $inOfficeStatus)
            ->where('sms_status', 'failed_balance')
            ->whereDate('created_at', today())
            ->count();

        return response()->json([
            'success'            => true,
            'out_of_balance'     => ($isOutOfBalance || $failedTodayCount > 0),
            'failed_today_count' => $failedTodayCount,
            'data'               => $cacheData,
        ]);
    }

    /**
     * تأكيد تجديد باقة/رصيد SMS وإعادة إرسال رسائل اليوم الفاشلة فقط في الخلفية.
     */
    public function confirmRechargeAndRetryToday(HttpSmsService $smsService)
    {
        $office = Auth::guard('office')->user();
        if (!$office) {
            return response()->json(['success' => false, 'message' => 'غير مصرح'], 401);
        }

        // 1. مسح قفل التوقف والعداد
        Cache::forget("sms_out_of_balance_office_{$office->id}");
        Cache::forget("sms_108_streak_office_{$office->id}");

        // 2. وضع علامة المراقبة الفورية لمدة 10 دقائق
        Cache::put("sms_retrying_after_recharge_office_{$office->id}", true, now()->addMinutes(10));

        // 3. جلب فقط طرود نفس اليوم التي فشلت ولا تزال في المكتب (تجاهل طرود الأمس والأيام السابقة نهائياً)
        $inOfficeStatus = defined(ParcelStatus::class . '::InOffice') ? ParcelStatus::InOffice : 'in_office';

        $parcelsToRetry = Parcel::where('office_id', $office->id)
            ->where('status', $inOfficeStatus)
            ->whereIn('sms_status', ['failed_balance', 'failed'])
            ->whereDate('created_at', today())
            ->orderBy('created_at', 'asc')
            ->get();

        $count = $parcelsToRetry->count();

        // وضع تيار SMS المحلي: نعيد مصفوفة local_sms_queue ليتكفل الـ PWA بإرسالها محلياً بدون استدعاء httpSMS
        if ($office->hasLocalSmsConfigured()) {
            $localSmsQueue = [];
            if ($count > 0) {
                $ids = $parcelsToRetry->pluck('id')->all();
                Parcel::whereIn('id', $ids)->update([
                    'sms_status'         => 'pending',
                    'sms_failure_reason' => null,
                ]);

                foreach ($parcelsToRetry as $p) {
                    $localSmsQueue[] = ParcelArrivalNotificationService::buildLocalSmsPayload($p, $office, false);
                }
            }

            return response()->json([
                'success'         => true,
                'count'           => $count,
                'local_sms_queue' => $localSmsQueue,
                'message'         => $count > 0
                    ? "تم تأكيد الشحن، وجاري إعادة إرسال رسائل {$count} طرد عبر تطبيق تيار SMS المحلي."
                    : 'تم تأكيد الشحن بنجاح (لا توجد طرود فاشلة معلقة لليوم).',
            ]);
        }

        if ($count > 0) {
            // 4. اعتبار الرسائل مرسلة تلقائياً (sent) وتصفير سبب الفشل (وإن فشل أي منها سيعيده الويب هوك إلى الفشل)
            $ids = $parcelsToRetry->pluck('id')->all();
            Parcel::whereIn('id', $ids)->update([
                'sms_status'         => 'sent',
                'sms_failure_reason' => null,
            ]);

            // 5. إرسال الرسائل في الخلفية عبر dispatch(...)->afterResponse()
            dispatch(function () use ($parcelsToRetry, $office) {
                if (empty($office->httpsms_api_key) || empty($office->httpsms_from_phone)) {
                    return;
                }

                $smsService = app(HttpSmsService::class);
                $defaultTemplate = "عميلنا العزيز،\nمكتب: {office} ({branch})\nتم استلام طردكم: {package}\nيرجى التوجه للفرع للاستلام. شكراً لتعاملكم معنا.";
                $template = !empty($office->sms_template) ? $office->sms_template : $defaultTemplate;

                foreach ($parcelsToRetry as $index => $p) {
                    // إذا وصل حدث 108 وتفعّل قفل الرصيد أثناء الإرسال نعيد الطرود المتبقية لحالة failed_balance ونوقف الإرسال
                    if (Cache::has("sms_out_of_balance_office_{$office->id}")) {
                        $remainingIds = $parcelsToRetry->slice($index)->pluck('id')->all();
                        if (!empty($remainingIds)) {
                            Parcel::whereIn('id', $remainingIds)->update([
                                'sms_status'         => 'failed_balance',
                                'sms_failure_reason' => 'انتهت باقة الرسائل أو نفد الرصيد في شريحة المكتب. يرجى شحن الباقة ثم الضغط على زر (إعادة إرسال).',
                            ]);
                        }
                        Log::warning("confirmRechargeAndRetryToday - توقف إعادة الإرسال للمكتب {$office->id} بسبب تجدد نفاد الرصيد (خطأ 108).");
                        break;
                    }

                    $smsBody = str_replace(
                        ['{office}', '{branch}', '{package}', '{receipt}', '{recipient}', '{region}', '{source_region}', '{slot}', '{slot_number}'],
                        [
                            $office->name,
                            $office->branch_name ?? '',
                            $p->package_type,
                            $p->receipt_number ?? '',
                            $p->recipient_name ?? '',
                            $p->source_region ?? '',
                            $p->source_region ?? '',
                            $p->slot_number ?? '',
                            $p->slot_number ?? '',
                        ],
                        $template
                    );
                    $smsBody = str_replace(' ()', '', $smsBody);

                    try {
                        $smsService->send(
                            $p->recipient_phone,
                            $smsBody,
                            $office->httpsms_api_key,
                            $office->httpsms_from_phone
                        );
                    } catch (\Throwable $e) {
                        Log::error("confirmRecharge retry error for parcel #{$p->id}: " . $e->getMessage());
                    }

                    sleep(1);
                }
            })->afterResponse();
        }

        return response()->json([
            'success' => true,
            'count'   => $count,
            'message' => $count > 0
                ? "تم تأكيد الشحن، وجاري إعادة إرسال رسائل {$count} طرد في الخلفية."
                : "تم تأكيد الشحن بنجاح (لا توجد طرود فاشلة معلقة لليوم).",
        ]);
    }

    /**
     * جلب إعدادات الاتصال المحلي بتطبيق "تيار SMS" (SMSGate) للمكتب المسجّل حالياً.
     */
    public function getLocalSmsConfig()
    {
        $office = Auth::guard('office')->user();
        if (! $office) {
            return response()->json(['enabled' => false], 401);
        }

        if (! $office->hasLocalSmsConfigured()) {
            return response()
                ->json(['enabled' => false])
                ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
        }

        return response()
            ->json([
                'enabled'            => true,
                'sms_provider'       => 'tiyar_local',
                'url'                => 'http://127.0.0.1:8080',
                'username'           => trim((string) $office->local_sms_username),
                'password'           => trim((string) $office->local_sms_password),
                'sim_number'         => (int) ($office->local_sms_sim ?: 1),
                'office_name'        => (string) $office->name,
                'branch_name'        => (string) ($office->branch_name ?? ''),
                'sms_template'       => ! empty($office->sms_template)
                                            ? (string) $office->sms_template
                                            : ParcelArrivalNotificationService::DEFAULT_SMS_TEMPLATE,
                'webhook_url'        => route('webhooks.tiyar-sms', $office->id),
                'webhook_secret'     => $office->ensureLocalSmsWebhookSecret(),
                'has_cloud_fallback' => ! empty($office->httpsms_api_key) && ! empty($office->httpsms_from_phone),
            ])
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
    }

    /**
     * تأكيد نتيجة الإرسال المحلي من الـ PWA مع دعم التحويل التلقائي لـ httpSMS كخطة احتياطية (Fallback).
     */
    public function reportLocalSmsResult(Request $request, Parcel $parcel, HttpSmsService $smsService)
    {
        $office = Auth::guard('office')->user();
        if (! $office || (int) $parcel->office_id !== (int) $office->id) {
            return response()->json([
                'success' => false,
                'message' => 'غير مصرح لك بإدارة هذا الطرد.',
            ], 403);
        }

        $validated = $request->validate([
            'status'              => ['required', 'in:sent,local_failed'],
            'provider_message_id' => ['nullable', 'string', 'max:100'],
            'fallback_to_cloud'   => ['nullable', 'boolean'],
            'error'               => ['nullable', 'string', 'max:500'],
        ]);

        $parcel->refresh();

        // 1. نجاح الإرسال المحلي عبر تطبيق تيار SMS
        if ($validated['status'] === 'sent') {
            $providerMsgId = isset($validated['provider_message_id']) ? trim((string) $validated['provider_message_id']) : '';
            $updates = [];

            if ($providerMsgId !== '') {
                $updates['sms_provider_message_id'] = $providerMsgId;
            }

            // عدم خفض الحالة إذا سبق الـ Webhook وحدّثها إلى delivered
            if ($parcel->sms_status !== 'delivered') {
                $updates['sms_status'] = 'sent';
                $updates['sms_failure_reason'] = null;
            }

            if (! empty($updates)) {
                $parcel->update($updates);
            }

            return response()->json([
                'success'       => true,
                'fallback_used' => false,
                'sms_status'    => $parcel->sms_status,
                'message'       => 'تم تأكيد إرسال الرسالة محلياً عبر تطبيق تيار SMS.',
            ]);
        }

        // 2. تعذر الوصول لتطبيق تيار SMS المحلي على الجوال
        $fallbackToCloud = $request->boolean('fallback_to_cloud');
        $hasCloudFallback = ! empty($office->httpsms_api_key) && ! empty($office->httpsms_from_phone);
        $alreadySentOrDelivered = in_array($parcel->sms_status, ['sent', 'delivered'], true);

        if ($fallbackToCloud && $hasCloudFallback && ! $alreadySentOrDelivered) {
            $smsBody = ParcelArrivalNotificationService::composeArrivalSmsBody($parcel, $office);
            $result = $smsService->send(
                $parcel->recipient_phone,
                $smsBody,
                $office->httpsms_api_key,
                $office->httpsms_from_phone
            );

            $cloudSuccess = ! empty($result['success']) || (is_bool($result) && $result);

            if ($cloudSuccess) {
                $parcel->update([
                    'sms_status'         => 'pending',
                    'sms_failure_reason' => null,
                ]);

                return response()->json([
                    'success'       => true,
                    'fallback_used' => true,
                    'sms_status'    => 'pending',
                    'message'       => 'تم التحويل التلقائي وإرسال الرسالة عبر البوابة السحابية الاحتياطية.',
                ]);
            }

            $cloudFailMsg = 'تعذر الاتصال بتطبيق تيار SMS المحلي وكذلك بالبوابة السحابية الاحتياطية. يرجى التحقق من الشبكة وإعادة المحاولة.';
            $parcel->update([
                'sms_status'         => 'failed',
                'sms_failure_reason' => $cloudFailMsg,
            ]);

            return response()->json([
                'success'       => false,
                'fallback_used' => true,
                'sms_status'    => 'failed',
                'message'       => $cloudFailMsg,
            ]);
        }

        if (! $alreadySentOrDelivered) {
            $localFailReason = 'تطبيق تيار SMS غير مشغّل على هذا الجوال. يرجى فتح التطبيق وتفعيل الخادم المحلي ثم إعادة الإرسال.';
            $parcel->update([
                'sms_status'         => 'failed',
                'sms_failure_reason' => $localFailReason,
            ]);
        }

        return response()->json([
            'success'       => true,
            'fallback_used' => false,
            'sms_status'    => $parcel->sms_status,
            'message'       => $parcel->sms_failure_reason ?? 'تم تحديث حالة الرسالة.',
        ]);
    }
}