<?php

namespace App\Services;

use App\Models\Office;
use App\Models\Parcel;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * خدمة موحدة لإرسال إشعارات وصول الطرد الوارد (SMS + جدولة واتساب)
 * تُستخدم عند تسجيل طرد وارد مباشر من المكتب أو عند تحويل طرد صادر إلى وارد في الفرع المستلم.
 */
class ParcelArrivalNotificationService
{
    public const DEFAULT_SMS_TEMPLATE = "عميلنا العزيز،\nمكتب: {office} ({branch})\nتم استلام طردكم: {package}\nيرجى التوجه للفرع للاستلام. شكراً لتعاملكم معنا.";

    /** عبارات تدل على انقطاع جلسة الواتساب في ردود Evolution Go */
    public const WHATSAPP_DISCONNECT_HINTS = [
        'not logged', 'not connected', 'disconnected', 'no session', 'logged out',
        'logout', 'not authenticated', 'session not found', 'instance not found',
        'connection refused', 'could not resolve', 'failed to connect', 'timed out',
    ];

    public function __construct(
        protected HttpSmsService $smsService,
        protected WhatsAppQueueScheduler $whatsAppQueueScheduler
    ) {}

    /**
     * تجهيز نص رسالة وصول الطرد الوارد وفق قالب المكتب أو القالب الافتراضي.
     */
    public static function composeArrivalSmsBody(Parcel $parcel, Office $office): string
    {
        $template = ! empty($office->sms_template) ? $office->sms_template : self::DEFAULT_SMS_TEMPLATE;

        $smsBody = str_replace(
            ['{office}', '{branch}', '{package}', '{receipt}', '{recipient}', '{region}', '{source_region}', '{slot}', '{slot_number}'],
            [
                $office->name,
                $office->branch_name ?? '',
                $parcel->package_type,
                $parcel->receipt_number ?? '',
                $parcel->recipient_name ?? '',
                $parcel->source_region ?? '',
                $parcel->source_region ?? '',
                $parcel->slot_number ?? '',
                $parcel->slot_number ?? '',
            ],
            $template
        );

        return str_replace(' ()', '', $smsBody);
    }

    /**
     * تنسيق رقم الجوال اليمني بالصيغة الدولية الموحدة (+967 + آخر 9 أرقام).
     */
    public static function formatYemeniInternationalPhone(string $phone): string
    {
        $eastern = ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩', '۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];
        $western = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9', '0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];
        $normalized = str_replace($eastern, $western, $phone);
        $digits = preg_replace('/[^0-9]/', '', $normalized);
        $lastNine = strlen($digits) >= 9 ? substr($digits, -9) : $digits;

        return '+967' . $lastNine;
    }

    /**
     * بناء كائن طلب الإرسال المحلي لتطبيق "تيار SMS" على جوال المكتب.
     *
     * @return array<string, mixed>
     */
    public static function buildLocalSmsPayload(Parcel $parcel, Office $office, bool $includeRequiredFlag = true): array
    {
        $payload = [
            'parcel_id'  => (string) $parcel->id,
            'to'         => self::formatYemeniInternationalPhone((string) $parcel->recipient_phone),
            'message'    => self::composeArrivalSmsBody($parcel, $office),
            'sim_number' => (int) ($office->local_sms_sim ?: 1),
        ];

        return $includeRequiredFlag
            ? array_merge(['required' => true], $payload)
            : $payload;
    }

    /**
     * تنفيذ مسار إشعارات الوصول المعتمد (SMS عبر تيار SMS المحلي أو httpSMS + جدولة واتساب عبر WhatsAppQueueScheduler).
     *
     * @return array{
     *     sms_sent: bool,
     *     sms_out_of_balance: bool,
     *     whatsapp_sent: bool,
     *     whatsapp_queued: bool,
     *     whatsapp_scheduled_at: ?Carbon,
     *     local_sms?: array<string, mixed>
     * }
     */
    public function notifyArrival(
        Parcel $parcel,
        Office $office,
        string $channel = 'both',
        ?HttpSmsService $smsServiceOverride = null
    ): array {
        $smsService = $smsServiceOverride ?? $this->smsService;
        $isSmsOutOfBalance = Cache::has("sms_out_of_balance_office_{$office->id}");
        $smsSent = false;
        $whatsappSent = false;
        $localSms = null;

        // 1. إرسال رسالة SMS إذا طُلب
        $usesLocalSms = $office->hasLocalSmsConfigured();
        $hasSmsGateway = ! empty($office->httpsms_api_key) && ! empty($office->httpsms_from_phone);

        if (in_array($channel, ['sms', 'both'], true)) {
            if ($isSmsOutOfBalance) {
                $parcel->update([
                    'sms_status'         => 'failed_balance',
                    'sms_failure_reason' => 'انتهت باقة الرسائل أو نفد الرصيد في شريحة المكتب. يرجى شحن الباقة ثم الضغط على زر (إعادة إرسال).',
                ]);
                $smsSent = false;
            } elseif ($usesLocalSms) {
                // وضع تيار SMS المحلي: نحفظ الحالة pending ونُرجع كائن local_sms ليتكفل الـ PWA بالإرسال المحلي المباشر
                $parcel->update([
                    'sms_status'         => 'pending',
                    'sms_failure_reason' => null,
                ]);
                $localSms = self::buildLocalSmsPayload($parcel, $office, true);
            } elseif ($hasSmsGateway) {
                $smsBody = self::composeArrivalSmsBody($parcel, $office);

                try {
                    $result = $smsService->send(
                        $parcel->recipient_phone,
                        $smsBody,
                        $office->httpsms_api_key,
                        $office->httpsms_from_phone
                    );

                    $smsSent = ! empty($result['success']) || (is_bool($result) && $result);

                    if ($smsSent) {
                        $parcel->update([
                            'sms_status'         => 'pending',
                            'sms_failure_reason' => null,
                        ]);
                    } else {
                        $parcel->update([
                            'sms_status'         => 'failed',
                            'sms_failure_reason' => 'تعذر الاتصال بخدمة الرسائل مؤقتاً. يرجى إعادة المحاولة بعد قليل، أو إرسال الرسالة يدوياً.',
                        ]);
                        Log::warning("ArrivalNotification - البوابة لم تؤكد النجاح للرقم: {$parcel->recipient_phone}");
                    }
                } catch (\Throwable $e) {
                    $parcel->update([
                        'sms_status'         => 'failed',
                        'sms_failure_reason' => 'تعذر الاتصال بخدمة الرسائل مؤقتاً. يرجى إعادة المحاولة بعد قليل، أو إرسال الرسالة يدوياً.',
                    ]);
                    Log::error("ArrivalNotification - خطأ SMS للرقم {$parcel->recipient_phone}: " . $e->getMessage());
                }
            }
        }

        // 2. جدولة إشعار الواتساب في الطابور الذكي بدلاً من الإرسال الفوري (حماية رقم المكتب من الحظر)
        $waQueue = $this->whatsAppQueueScheduler->scheduleForParcel(
            $parcel,
            $office,
            in_array($channel, ['whatsapp', 'both'], true)
        );

        $resultPayload = [
            'sms_sent'              => $smsSent,
            'sms_out_of_balance'    => $isSmsOutOfBalance,
            'whatsapp_sent'         => $whatsappSent,
            'whatsapp_queued'       => (bool) $waQueue['queued'],
            'whatsapp_scheduled_at' => $waQueue['scheduled_at'],
        ];

        if ($localSms !== null) {
            $resultPayload['local_sms'] = $localSms;
        }

        return $resultPayload;
    }

    /**
     * التحقق مما إذا كان فشل طلب Evolution Go يعود إلى انقطاع جلسة الواتساب أو تعذر الوصول لخادم البوابة.
     */
    public static function isWhatsAppDisconnectError(array $result): bool
    {
        if (! isset($result['status'])) {
            return true;
        }

        if (in_array((int) $result['status'], [401, 403], true)) {
            return true;
        }

        $message = strtolower((string) ($result['message'] ?? '') . ' ' . json_encode($result['data'] ?? ''));
        foreach (self::WHATSAPP_DISCONNECT_HINTS as $hint) {
            if (str_contains($message, $hint)) {
                return true;
            }
        }

        return false;
    }

    /**
     * إرسال إشعار وصول الطرد عبر الواتساب (صورة + نص Spintax عند تفعيل parcel_photo وتوفر الصورة، مع Fallback نصي تلقائي).
     */
    public static function dispatchArrivalWhatsApp(
        Parcel $parcel,
        Office $office,
        WhatsAppService $wa,
        WhatsAppMessageComposer $composer,
        ?int $delay = null
    ): array {
        $message = $composer->composeArrival($office, $parcel, $wa);
        $photoPath = trim((string) ($parcel->photo_path ?? ''));

        if ($office->hasFeature('parcel_photo') && $photoPath !== '') {
            $disk = Storage::disk('public');

            if ($disk->exists($photoPath)) {
                $mediaUrl = $disk->url($photoPath);
                $mediaResult = $wa->sendMedia(
                    $parcel->recipient_phone,
                    $mediaUrl,
                    'image',
                    $message,
                    null,
                    $delay
                );

                if (! empty($mediaResult['success'])) {
                    return array_merge($mediaResult, [
                        'used_media'    => true,
                        'fallback_text' => false,
                    ]);
                }

                // إذا كان السبب انقطاع جلسة الواتساب، لا نحوّل إلى sendText بل نعيد الخطأ لمعالجة الانقطاع المعتادة
                if (self::isWhatsAppDisconnectError($mediaResult)) {
                    return array_merge($mediaResult, [
                        'used_media'    => true,
                        'fallback_text' => false,
                    ]);
                }

                Log::warning("WhatsApp arrival media send failed for parcel #{$parcel->id}; falling back to sendText.", [
                    'office_id'  => $office->id,
                    'parcel_id'  => $parcel->id,
                    'photo_path' => $photoPath,
                    'status'     => $mediaResult['status'] ?? null,
                    'message'    => $mediaResult['message'] ?? null,
                ]);
            } else {
                Log::warning("WhatsApp arrival photo missing on public disk for parcel #{$parcel->id}; falling back to sendText.", [
                    'office_id'  => $office->id,
                    'parcel_id'  => $parcel->id,
                    'photo_path' => $photoPath,
                ]);
            }

            $fallbackResult = $wa->sendText($parcel->recipient_phone, $message, $delay);

            return array_merge($fallbackResult, [
                'used_media'    => false,
                'fallback_text' => true,
            ]);
        }

        $textResult = $wa->sendText($parcel->recipient_phone, $message, $delay);

        return array_merge($textResult, [
            'used_media'    => false,
            'fallback_text' => false,
        ]);
    }
}
