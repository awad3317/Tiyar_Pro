<?php

namespace App\Http\Controllers\Office;

use App\Http\Controllers\Controller;
use App\Models\BulkWhatsAppMessage;
use App\Models\Office;
use App\Services\WhatsAppMessageComposer;
use App\Services\WhatsAppQueueScheduler;
use App\Services\WhatsAppService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class BulkWhatsAppController extends Controller
{
    public const MAX_BATCH_SIZE = 200;

    public function index(
        WhatsAppService $whatsAppService,
        WhatsAppQueueScheduler $scheduler,
        WhatsAppMessageComposer $composer
    ) {
        /** @var Office $office */
        $office = Auth::guard('office')->user();
        $wa = $whatsAppService->forOffice($office);
        $isWaConfigured = $wa->isConfigured();
        $isWaOnline = $isWaConfigured && ! $scheduler->isOfficeOffline((int) $office->id);

        $queueStats = $this->buildQueueStats($office, $isWaConfigured, $isWaOnline);

        return response()
            ->view('office.bulk-whatsapp.index', [
                'office'              => $office,
                'isWaConfigured'      => $isWaConfigured,
                'isWaOnline'          => $isWaOnline,
                'queueStats'          => $queueStats,
                'maxBatchSize'        => self::MAX_BATCH_SIZE,
                'fixedCampaignText'   => WhatsAppMessageComposer::FIXED_ZAJEL_CAMPAIGN_DISPLAY,
                'sampleVariantText'   => $composer->composeFixedCampaignVariant(),
            ])
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
    }

    public function queueStatus(WhatsAppService $whatsAppService, WhatsAppQueueScheduler $scheduler): JsonResponse
    {
        /** @var Office $office */
        $office = Auth::guard('office')->user();
        $wa = $whatsAppService->forOffice($office);
        $isWaConfigured = $wa->isConfigured();
        $isWaOnline = $isWaConfigured && ! $scheduler->isOfficeOffline((int) $office->id);

        return response()->json([
            'success' => true,
            'stats'   => $this->buildQueueStats($office, $isWaConfigured, $isWaOnline),
        ]);
    }

    public function previewVariant(WhatsAppMessageComposer $composer): JsonResponse
    {
        return response()->json([
            'success' => true,
            'variant' => $composer->composeFixedCampaignVariant(),
        ]);
    }

    public function cancelPending(WhatsAppService $whatsAppService, WhatsAppQueueScheduler $scheduler): JsonResponse
    {
        /** @var Office $office */
        $office = Auth::guard('office')->user();

        $cancelled = BulkWhatsAppMessage::query()
            ->where('office_id', $office->id)
            ->where('status', 'pending')
            ->update(['status' => 'cancelled']);

        $wa = $whatsAppService->forOffice($office);
        $isWaConfigured = $wa->isConfigured();
        $isWaOnline = $isWaConfigured && ! $scheduler->isOfficeOffline((int) $office->id);

        return response()->json([
            'success'         => true,
            'cancelled_count' => $cancelled,
            'stats'           => $this->buildQueueStats($office, $isWaConfigured, $isWaOnline),
            'message'         => $cancelled > 0
                ? "تم إلغاء {$cancelled} رسالة معلقة في الطابور بنجاح."
                : 'لا توجد رسائل معلقة لإلغائها حالياً.',
        ]);
    }

    public function send(
        Request $request,
        WhatsAppService $whatsAppService,
        WhatsAppQueueScheduler $scheduler
    ): JsonResponse {
        /** @var Office $office */
        $office = Auth::guard('office')->user();

        $rawPhones = $request->input('phones', []);
        if (! is_array($rawPhones) || empty($rawPhones)) {
            return response()->json([
                'success' => false,
                'message' => 'يرجى اختيار رقم جوال واحد على الأقل للإرسال.',
            ], 422);
        }

        $validPhones = [];
        $seen = [];
        foreach ($rawPhones as $rawPhone) {
            $normalized = $this->extractYemeniMobile((string) $rawPhone);
            if ($normalized !== null && ! isset($seen[$normalized])) {
                $seen[$normalized] = true;
                $validPhones[] = $normalized;
            }
        }

        if (empty($validPhones)) {
            return response()->json([
                'success' => false,
                'message' => 'لم يتم العثور على أرقام جوال يمنية صالحة (يجب أن تبدأ بـ 7 وتتكون من 9 أرقام).',
            ], 422);
        }

        if (count($validPhones) > self::MAX_BATCH_SIZE) {
            return response()->json([
                'success' => false,
                'message' => 'الحد الأقصى للدفعة الواحدة هو ' . self::MAX_BATCH_SIZE . ' رقم لضمان استقرار الإرسال.',
            ], 422);
        }

        $wa = $whatsAppService->forOffice($office)->withConfig(['timeout' => 4]);
        if (! $wa->isConfigured()) {
            return response()->json([
                'success' => false,
                'message' => 'إعدادات الواتساب غير مكتملة لهذا المكتب. يرجى مراجعة إعدادات الواتساب أولاً.',
            ], 422);
        }

        // إذا كانت الجلسة مسجلة كمنقطعة في الكاش، نتحقق منها مباشرة مرة واحدة قبل الرفض
        if ($scheduler->isOfficeOffline((int) $office->id)) {
            try {
                $liveStatus = $wa->getStatus();
                $isLoggedIn = (bool) data_get($liveStatus, 'data.LoggedIn', false)
                    || (bool) data_get($liveStatus, 'connected', false);

                if ($isLoggedIn) {
                    $scheduler->markOfficeOnline((int) $office->id);
                } else {
                    return response()->json([
                        'success' => false,
                        'offline' => true,
                        'message' => 'جلسة الواتساب غير متصلة حالياً. يرجى ربط الواتساب من صفحة الإعدادات قبل جدولة الأرقام.',
                    ], 422);
                }
            } catch (\Throwable) {
                return response()->json([
                    'success' => false,
                    'offline' => true,
                    'message' => 'تعذر التحقق من اتصال جلسة الواتساب حالياً. يرجى التأكد من ربط الواتساب والمحاولة مجدداً.',
                ], 422);
            }
        }

        // درع الحماية ضد تكرار الإعلان لنفس الرقم: استبعاد أي رقم سبق إرساله أو جدولته خلال آخر 5 أيام
        $alreadySentOrQueued = BulkWhatsAppMessage::query()
            ->where('office_id', $office->id)
            ->whereIn('status', ['pending', 'sent'])
            ->where('created_at', '>=', now()->subDays(5))
            ->whereIn('recipient_phone', $validPhones)
            ->pluck('recipient_phone')
            ->flip()
            ->all();

        $phonesToQueue = [];
        $skippedDuplicates = 0;
        foreach ($validPhones as $phone) {
            if (isset($alreadySentOrQueued[$phone])) {
                $skippedDuplicates++;
            } else {
                $phonesToQueue[] = $phone;
            }
        }

        if (empty($phonesToQueue)) {
            return response()->json([
                'success' => false,
                'message' => 'جميع الأرقام المختارة سبق إرسال أو جدولة هذه الحملة لها مسبقاً (تم منع التكرار لحماية الرقم من الحظر).',
            ], 422);
        }

        $scheduleResult = $scheduler->scheduleCampaignPhones($phonesToQueue, $office);
        $queuedCount = (int) $scheduleResult['queued_count'];
        $lastAt = $scheduleResult['last_scheduled_at'];
        $estimatedMinutes = $lastAt instanceof Carbon
            ? max(1, (int) ceil(now()->diffInSeconds($lastAt, false) / 60))
            : 0;

        $stats = $this->buildQueueStats($office, true, true);

        $msg = "تمت جدولة {$queuedCount} رقم بنجاح لإرسال رسالة الحملة بأمان دون حظر!";
        if ($skippedDuplicates > 0) {
            $msg .= " (وتم تخطي {$skippedDuplicates} رقم سبق جدولته/إرساله لمنع التكرار).";
        }

        return response()->json([
            'success'            => true,
            'count'              => $queuedCount,
            'queued_count'       => $queuedCount,
            'skipped_duplicates' => $skippedDuplicates,
            'first_scheduled_at' => $scheduleResult['first_scheduled_at']?->toIso8601String(),
            'last_scheduled_at'  => $lastAt?->toIso8601String(),
            'estimated_minutes'  => $estimatedMinutes,
            'stats'              => $stats,
            'message'            => $msg,
        ]);
    }

    private function buildQueueStats(Office $office, bool $isWaConfigured, bool $isWaOnline): array
    {
        $now = now();

        $pendingQuery = BulkWhatsAppMessage::query()
            ->where('office_id', $office->id)
            ->where('status', 'pending');

        $pendingCount = (int) (clone $pendingQuery)->count();
        $lastScheduledRaw = (clone $pendingQuery)->max('scheduled_at');
        $lastScheduled = $lastScheduledRaw ? Carbon::parse($lastScheduledRaw) : null;

        $sentCount = (int) BulkWhatsAppMessage::query()
            ->where('office_id', $office->id)
            ->where('status', 'sent')
            ->where('created_at', '>=', $now->copy()->subDays(5))
            ->count();

        $failedCount = (int) BulkWhatsAppMessage::query()
            ->where('office_id', $office->id)
            ->where('status', 'failed')
            ->where('created_at', '>=', $now->copy()->subDays(5))
            ->count();

        $remainingMinutes = ($pendingCount > 0 && $lastScheduled && $lastScheduled->greaterThan($now))
            ? max(1, (int) ceil($now->diffInSeconds($lastScheduled, false) / 60))
            : 0;

        return [
            'is_wa_configured'  => $isWaConfigured,
            'is_wa_online'      => $isWaOnline,
            'pending_count'     => $pendingCount,
            'sent_count'        => $sentCount,
            'failed_count'      => $failedCount,
            'remaining_minutes' => $remainingMinutes,
            'last_scheduled_at' => $lastScheduled?->toIso8601String(),
        ];
    }

    private function extractYemeniMobile(string $raw): ?string
    {
        $eastern = ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩', '۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];
        $western = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9', '0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];
        $normalized = str_replace($eastern, $western, $raw);
        $digits = preg_replace('/\D+/', '', $normalized) ?? '';

        if ($digits === '') {
            return null;
        }

        if (str_starts_with($digits, '00967')) {
            $digits = substr($digits, 5);
        } elseif (str_starts_with($digits, '967') && strlen($digits) >= 12) {
            $digits = substr($digits, 3);
        }

        if (str_starts_with($digits, '0') && strlen($digits) === 10) {
            $digits = substr($digits, 1);
        }

        if (strlen($digits) > 9) {
            $last9 = substr($digits, -9);
            if (preg_match('/^7[01378]\d{7}$/', $last9)) {
                $digits = $last9;
            }
        }

        return preg_match('/^7[01378]\d{7}$/', $digits) ? $digits : null;
    }
}
