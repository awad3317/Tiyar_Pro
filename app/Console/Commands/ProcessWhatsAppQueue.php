<?php

namespace App\Console\Commands;

use App\Models\BulkWhatsAppMessage;
use App\Models\Office;
use App\Models\Parcel;
use App\Services\WhatsAppMessageComposer;
use App\Services\WhatsAppQueueScheduler;
use App\Services\WhatsAppService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class ProcessWhatsAppQueue extends Command
{
    protected $signature = 'whatsapp:process-queue';
    protected $description = 'معالجة طابور إشعارات الواتساب: طرد واحد فقط لكل مكتب في الدقيقة مع إلغاء الرسائل عند انقطاع الواتساب';

    /** عبارات تدل على انقطاع جلسة الواتساب في ردود Evolution Go */
    private const DISCONNECT_HINTS = [
        'not logged', 'not connected', 'disconnected', 'no session', 'logged out',
        'logout', 'not authenticated', 'session not found', 'instance not found',
        'connection refused', 'could not resolve', 'failed to connect', 'timed out',
    ];

    public function handle(
        WhatsAppService $whatsAppService,
        WhatsAppMessageComposer $composer,
        WhatsAppQueueScheduler $scheduler
    ): int {
        $now = now();

        // 1. إغلاق الرسائل التي لم يعد لها معنى (طرد مُسلّم/مُرتجع، أو مضى عليه أكثر من 24 ساعة، أو بلا موعد)
        $expired = Parcel::query()
            ->where('whatsapp_status', 'pending')
            ->where(function ($q) use ($now) {
                $q->whereIn('status', ['delivered', 'returned'])
                  ->orWhere('created_at', '<', $now->copy()->subHours(24))
                  ->orWhereNull('whatsapp_scheduled_at');
            })
            ->update(['whatsapp_status' => 'sent', 'whatsapp_sent_at' => $now]);

        if ($expired > 0) {
            $this->line("Closed {$expired} stale pending WhatsApp notification(s).");
        }

        // 2. المكاتب التي لديها رسالة مستحقة الآن (من الطرود أو من حملة الواتساب الجماعي)
        $parcelOfficeIds = Parcel::query()
            ->where('whatsapp_status', 'pending')
            ->where('whatsapp_scheduled_at', '<=', $now)
            ->distinct()
            ->pluck('office_id');

        $hasBulkTable = Schema::hasTable('bulk_whatsapp_messages');
        $bulkOfficeIds = collect();
        if ($hasBulkTable) {
            // لا نلغي أي رسالة مجدولة مستقبلياً مهما كبر حجم الدفعة (حتى لو استمرت عدة أيام)، ونلغي فقط ما فات موعده بأكثر من 7 أيام
            BulkWhatsAppMessage::query()
                ->where('status', 'pending')
                ->where(function ($q) use ($now) {
                    $q->where('scheduled_at', '<', $now->copy()->subDays(7))
                        ->orWhereNull('scheduled_at');
                })
                ->update(['status' => 'cancelled', 'error_message' => 'انتهت مهلة الجدولة']);

            $bulkOfficeIds = BulkWhatsAppMessage::query()
                ->where('status', 'pending')
                ->where('scheduled_at', '<=', $now)
                ->distinct()
                ->pluck('office_id');
        }

        $officeIds = $parcelOfficeIds->merge($bulkOfficeIds)->unique()->values();

        if ($officeIds->isEmpty()) {
            return Command::SUCCESS;
        }

        $offices = Office::whereIn('id', $officeIds)->get()->keyBy('id');

        foreach ($officeIds as $officeId) {
            $officeId = (int) $officeId;
            $office = $offices->get($officeId);

            try {
                $this->processOffice($officeId, $office, $whatsAppService, $composer, $scheduler, $hasBulkTable);
            } catch (\Throwable $e) {
                Log::error("whatsapp:process-queue office {$officeId} error: " . $e->getMessage());
                $this->error("Office {$officeId}: " . $e->getMessage());
            }
        }

        return Command::SUCCESS;
    }

    private function processOffice(
        int $officeId,
        ?Office $office,
        WhatsAppService $whatsAppService,
        WhatsAppMessageComposer $composer,
        WhatsAppQueueScheduler $scheduler,
        bool $hasBulkTable = false
    ): void {
        $wa = $office ? $whatsAppService->forOffice($office) : null;

        // مكتب محذوف/معطل/غير مهيأ أو واتسابه مفصول حسب الكاش: إلغاء رسائل الطرود المستحقة وإبقاء الحملة معلقة حتى يعود الاتصال
        if (! $office || ! $office->is_active || ! $wa->isConfigured() || $scheduler->isOfficeOffline($officeId)) {
            $cancelled = $this->cancelDueForOffice($officeId);
            $this->warn("Office {$officeId}: WhatsApp unavailable, cancelled {$cancelled} due notification(s).");
            return;
        }

        // قاعدة صارمة: رسالة واحدة فقط لكل مكتب في هذه الدقيقة (الأولوية لإشعارات الطرود الفعلية، ثم رسالة حملة جماعية)
        $parcel = Parcel::query()
            ->where('office_id', $officeId)
            ->where('whatsapp_status', 'pending')
            ->where('whatsapp_scheduled_at', '<=', now())
            ->orderBy('whatsapp_scheduled_at')
            ->first();

        if (! $parcel) {
            if ($hasBulkTable) {
                $this->processDueCampaignMessage($officeId, $office, $wa, $composer, $scheduler);
            }
            return;
        }

        // حجز ذري للطرد قبل الإرسال لمنع إرساله مرتين تحت أي ظرف
        $claimed = Parcel::query()
            ->whereKey($parcel->id)
            ->where('whatsapp_status', 'pending')
            ->whereNotIn('status', ['delivered', 'returned'])
            ->where('created_at', '>=', now()->subHours(24))
            ->update(['whatsapp_status' => 'sent', 'whatsapp_sent_at' => now()]);

        if ($claimed === 0) {
            // تغيرت حالته (تم تسليمه أو انتهت صلاحيته) بين الجلب والحجز
            Parcel::query()->whereKey($parcel->id)->where('whatsapp_status', 'pending')
                ->update(['whatsapp_status' => 'sent', 'whatsapp_sent_at' => now()]);
            return;
        }

        $message = $composer->composeArrival($office, $parcel, $wa);

        // delay يجعل Evolution Go يُظهر "يكتب الآن..." للمستلم قبل وصول الرسالة
        $result = $wa->sendText($parcel->recipient_phone, $message, random_int(4000, 9000));

        if (! empty($result['success'])) {
            $scheduler->markOfficeOnline($officeId);
            Parcel::query()->whereKey($parcel->id)->update(['whatsapp_sent_at' => now()]);
            $this->info("Office {$officeId}: sent WhatsApp for parcel {$parcel->id}.");
            return;
        }

        if ($this->isDisconnectError($result)) {
            // الطرد الحالي يبقى sent (ملغى) ونلغي باقي رسائل المكتب المستحقة
            $scheduler->markOfficeOffline($officeId);
            $cancelled = $this->cancelDueForOffice($officeId);
            Log::warning("whatsapp:process-queue office {$officeId} disconnected: " . ($result['message'] ?? 'unknown') . " — cancelled {$cancelled} more.");
            $this->warn("Office {$officeId}: WhatsApp disconnected, cancelled current + {$cancelled} due notification(s).");
            return;
        }

        // فشل لسبب آخر (رقم غير مسجل في واتساب مثلاً)
        Parcel::query()->whereKey($parcel->id)->update(['whatsapp_status' => 'failed']);
        Log::warning("whatsapp:process-queue parcel {$parcel->id} failed: " . ($result['message'] ?? 'unknown'));
        $this->warn("Office {$officeId}: failed parcel {$parcel->id}.");
    }

    private function processDueCampaignMessage(
        int $officeId,
        Office $office,
        WhatsAppService $wa,
        WhatsAppMessageComposer $composer,
        WhatsAppQueueScheduler $scheduler
    ): void {
        $campaignItem = BulkWhatsAppMessage::query()
            ->where('office_id', $officeId)
            ->where('status', 'pending')
            ->where('scheduled_at', '<=', now())
            ->orderBy('scheduled_at')
            ->first();

        if (! $campaignItem) {
            return;
        }

        // حجز ذري للرسالة قبل الإرسال لمنع الإرسال المزدوج تحت أي ظرف
        $claimed = BulkWhatsAppMessage::query()
            ->whereKey($campaignItem->id)
            ->where('status', 'pending')
            ->update([
                'status'  => 'sent',
                'sent_at' => now(),
            ]);

        if ($claimed === 0) {
            return;
        }

        // توليد نسخة متغيرة فريدة ومحمية من الحظر لرسالة الزاجل الثابتة
        $message = $composer->composeFixedCampaignVariant();

        // محاكاة الكتابة البشرية "يكتب الآن..." لمدة 5 إلى 10 ثوانٍ قبل وصول الرسالة
        $result = $wa->sendText($campaignItem->recipient_phone, $message, random_int(5000, 10000));

        if (! empty($result['success'])) {
            $scheduler->markOfficeOnline($officeId);
            BulkWhatsAppMessage::query()->whereKey($campaignItem->id)->update([
                'sent_at'       => now(),
                'error_message' => null,
            ]);
            $this->info("Office {$officeId}: sent bulk campaign WhatsApp #{$campaignItem->id}.");
            return;
        }

        if ($this->isDisconnectError($result)) {
            // عند انقطاع جلسة الواتساب نعيد الرسالة إلى pending (لا تضيع الحملة!) حتى يعيد المكتب ربط الجلسة
            $scheduler->markOfficeOffline($officeId);
            BulkWhatsAppMessage::query()->whereKey($campaignItem->id)->update([
                'status'        => 'pending',
                'sent_at'       => null,
                'scheduled_at'  => now()->addMinutes(5),
                'error_message' => 'بانتظار إعادة اتصال جلسة الواتساب',
            ]);
            Log::warning("whatsapp:process-queue office {$officeId} disconnected during bulk campaign #{$campaignItem->id}.");
            return;
        }

        $errMsg = mb_substr(trim((string) ($result['message'] ?? 'تعذر الإرسال (قد لا يكون الرقم مسجلاً في واتساب)')), 0, 250);
        BulkWhatsAppMessage::query()->whereKey($campaignItem->id)->update([
            'status'        => 'failed',
            'error_message' => $errMsg,
        ]);
        Log::warning("whatsapp:process-queue bulk campaign #{$campaignItem->id} failed: {$errMsg}");
    }

    private function cancelDueForOffice(int $officeId): int
    {
        return Parcel::query()
            ->where('office_id', $officeId)
            ->where('whatsapp_status', 'pending')
            ->where('whatsapp_scheduled_at', '<=', now())
            ->update(['whatsapp_status' => 'sent', 'whatsapp_sent_at' => now()]);
    }

    private function isDisconnectError(array $result): bool
    {
        // استثناء في الاتصال بالسيرفر نفسه (لا يوجد كود HTTP)
        if (! isset($result['status'])) {
            return true;
        }

        if (in_array((int) $result['status'], [401, 403], true)) {
            return true;
        }

        $message = strtolower((string) ($result['message'] ?? '') . ' ' . json_encode($result['data'] ?? ''));
        foreach (self::DISCONNECT_HINTS as $hint) {
            if (str_contains($message, $hint)) {
                return true;
            }
        }

        return false;
    }
}

