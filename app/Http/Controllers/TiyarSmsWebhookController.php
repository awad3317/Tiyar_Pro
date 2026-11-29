<?php

namespace App\Http\Controllers;

use App\Models\Office;
use App\Models\Parcel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class TiyarSmsWebhookController extends Controller
{
    /**
     * استقبال أحداث الويب هوك القادمة من تطبيق "تيار SMS" (المبني على SMSGate) لمكتب محدد.
     */
    public function handle(Request $request, Office $office): JsonResponse
    {
        // 1. التحقق الصارم من التوقيع القياسي لـ SMSGate عند وجود مفتاح ويب هوك للمكتب
        if (! empty($office->local_sms_webhook_secret)) {
            $rawBody = $request->getContent();
            $timestamp = (string) $request->header('X-Timestamp', '');
            $providedSig = trim((string) $request->header('X-Signature', ''));

            if (str_starts_with(strtolower($providedSig), 'sha256=')) {
                $providedSig = substr($providedSig, 7);
            }

            $expectedSig = hash_hmac('sha256', $rawBody . $timestamp, (string) $office->local_sms_webhook_secret);

            if ($providedSig === '' || ! hash_equals(strtolower($expectedSig), strtolower($providedSig))) {
                Log::warning("TiyarSmsWebhook: رفض توقيع غير صالح للمكتب #{$office->id}.");

                return response()->json([
                    'ok'      => false,
                    'message' => 'Invalid webhook signature.',
                ], 401);
            }
        }

        // 2. استخراج نوع الحدث والحمولة (payload)
        $event = trim((string) ($request->input('event') ?? ''));
        $payload = $request->input('payload');
        if (! is_array($payload)) {
            $payload = $request->all();
        }

        if (! in_array($event, ['sms:sent', 'sms:delivered', 'sms:failed', 'sms:cancelled'], true)) {
            return response()->json([
                'ok'      => true,
                'ignored' => true,
                'event'   => $event,
            ]);
        }

        $messageId = isset($payload['messageId']) ? trim((string) $payload['messageId']) : '';
        $phoneNumber = (string) ($payload['recipient'] ?? $payload['phoneNumber'] ?? '');

        $parcel = $this->findTargetParcel($office, $messageId, $phoneNumber);

        if (! $parcel) {
            return response()->json([
                'ok'      => true,
                'matched' => false,
                'event'   => $event,
            ]);
        }

        // ربط معرّف الرسالة بالطرد إن عُثر عليه عبر الخطة البديلة ولم يكن مرتبطاً بعد
        $extraUpdates = [];
        if ($messageId !== '' && empty($parcel->sms_provider_message_id)) {
            $extraUpdates['sms_provider_message_id'] = mb_substr($messageId, 0, 100);
        }

        if ($event === 'sms:sent') {
            // عدم خفض الحالة إذا وصلت الرسالة فعلياً (delivered) قبل وصول حدث sent
            if ($parcel->sms_status !== 'delivered') {
                $parcel->update(array_merge($extraUpdates, [
                    'sms_status'         => 'sent',
                    'sms_failure_reason' => null,
                ]));
            } elseif (! empty($extraUpdates)) {
                $parcel->update($extraUpdates);
            }
        } elseif ($event === 'sms:delivered') {
            $parcel->update(array_merge($extraUpdates, [
                'sms_status'         => 'delivered',
                'sms_failure_reason' => null,
            ]));

            Cache::forget("sms_out_of_balance_office_{$office->id}");
            Cache::forget("sms_108_streak_office_{$office->id}");
            Cache::forget("sms_retrying_after_recharge_office_{$office->id}");
        } elseif ($event === 'sms:failed') {
            $rawReason = trim((string) ($payload['reason'] ?? $payload['error'] ?? $payload['errorCode'] ?? $payload['code'] ?? ''));
            $isBalanceError = $this->isOutOfBalanceReason($rawReason);

            $statusToSet = $isBalanceError ? 'failed_balance' : 'failed';
            $arabicReason = $this->formatArabicFailureReason($rawReason, $isBalanceError);

            $parcel->update(array_merge($extraUpdates, [
                'sms_status'         => $statusToSet,
                'sms_failure_reason' => $arabicReason,
            ]));

            if ($isBalanceError) {
                $streakKey = "sms_108_streak_office_{$office->id}";
                $streak = (int) Cache::get($streakKey, 0) + 1;
                Cache::put($streakKey, $streak, now()->addHours(6));

                Cache::put("sms_out_of_balance_office_{$office->id}", [
                    'out_of_balance' => true,
                    'error_code'     => $rawReason ?: '108',
                    'sim'            => 'SIM' . ($office->local_sms_sim ?: 1),
                    'streak'         => $streak,
                    'triggered_at'   => now()->toIso8601String(),
                    'message'        => $arabicReason,
                ], now()->addHours(12));
            }
        } elseif ($event === 'sms:cancelled') {
            $parcel->update(array_merge($extraUpdates, [
                'sms_status'         => 'failed',
                'sms_failure_reason' => 'تم إلغاء إرسال الرسالة من تطبيق تيار SMS.',
            ]));
        }

        return response()->json([
            'ok'        => true,
            'matched'   => true,
            'event'     => $event,
            'parcel_id' => $parcel->id,
        ]);
    }

    /**
     * البحث عن الطرد داخل نطاق المكتب:
     * 1) أولاً عبر sms_provider_message_id === messageId
     * 2) كخطة بديلة: طرد اليوم المعلّق المطابق لرقم الهاتف داخل نفس المكتب
     */
    protected function findTargetParcel(Office $office, string $messageId, string $phoneNumber): ?Parcel
    {
        if ($messageId !== '') {
            $byMessageId = Parcel::where('office_id', $office->id)
                ->where('sms_provider_message_id', $messageId)
                ->first();

            if ($byMessageId) {
                return $byMessageId;
            }
        }

        $digits = preg_replace('/[^0-9]/', '', $phoneNumber);
        if ($digits === '') {
            return null;
        }

        $shortPhone = strlen($digits) >= 9 ? substr($digits, -9) : $digits;

        $todayParcels = Parcel::where('office_id', $office->id)
            ->where('recipient_phone', 'LIKE', "%{$shortPhone}%")
            ->whereDate('created_at', today())
            ->latest('created_at')
            ->get();

        if ($todayParcels->isEmpty()) {
            return null;
        }

        $strictPending = $todayParcels->filter(
            fn (Parcel $p) => in_array($p->sms_status, [null, 'pending'], true)
        );
        if ($strictPending->isNotEmpty()) {
            return $strictPending->last();
        }

        $nonDelivered = $todayParcels->filter(
            fn (Parcel $p) => $p->sms_status !== 'delivered'
        );

        return ($nonDelivered->isNotEmpty() ? $nonDelivered->last() : $todayParcels->first());
    }

    protected function isOutOfBalanceReason(string $rawReason): bool
    {
        if ($rawReason === '') {
            return false;
        }

        $upper = mb_strtoupper($rawReason);

        return str_contains($upper, '108')
            || str_contains($upper, 'BALANCE')
            || str_contains($upper, 'INSUFFICIENT')
            || str_contains($upper, 'NO_CREDIT')
            || str_contains($upper, 'CREDIT')
            || str_contains($rawReason, 'رصيد')
            || str_contains($rawReason, 'باقة');
    }

    protected function formatArabicFailureReason(string $rawReason, bool $isBalanceError): string
    {
        if ($isBalanceError) {
            return 'انتهت باقة الرسائل أو نفد الرصيد في شريحة المكتب. يرجى شحن الباقة ثم الضغط على زر (إعادة إرسال).';
        }

        $upper = strtoupper($rawReason);

        if (str_contains($upper, 'NO_SERVICE') || str_contains($upper, 'RADIO_OFF')) {
            return 'لا توجد تغطية شبكة في شريحة المكتب (أو وضع الطيران مفعّل). يرجى التأكد من توفر الشبكة في الهاتف ثم إعادة الإرسال.';
        }

        if (str_contains($upper, 'LIMIT_EXCEEDED')) {
            return 'تم تجاوز حد إرسال الرسائل المؤقت في نظام الهاتف. يرجى الانتظار قليلاً ثم إعادة المحاولة.';
        }

        if (str_contains($upper, 'GENERIC_FAILURE')) {
            return 'تعذر إرسال الرسالة من شريحة المكتب: يرجى التأكد من الرصيد وصحة رقم هاتف المستلم.';
        }

        return 'تعذر إرسال الرسالة تلقائياً عبر تطبيق تيار SMS. يرجى التأكد من الشبكة والرصيد ثم إعادة المحاولة.';
    }
}
