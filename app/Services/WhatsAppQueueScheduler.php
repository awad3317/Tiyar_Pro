<?php

namespace App\Services;

use App\Models\BulkWhatsAppMessage;
use App\Models\Office;
use App\Models\Parcel;
use Carbon\Carbon;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * جدولة إشعارات الواتساب لكل مكتب بشكل مستقل مع فواصل عشوائية واستراحات بشرية
 * لمنع إطلاق عشرات الرسائل في دقائق معدودة (السبب الرئيسي لحظر أرقام المكاتب).
 */
class WhatsAppQueueScheduler
{
    public const STATUS_CACHE_PREFIX = 'whatsapp_status_office_';

    // الفاصل العادي بين رسالتين لنفس المكتب (ثوانٍ)
    private const GAP_MIN = 65;
    private const GAP_MAX = 140;

    // أول رسالة عندما يكون طابور المكتب فارغاً (ثوانٍ)
    private const FIRST_MIN = 20;
    private const FIRST_MAX = 45;

    // استراحة بشرية إجبارية كل 15 رسالة متتالية (ثوانٍ: 8 - 15 دقيقة)
    private const BREAK_EVERY = 15;
    private const BREAK_MIN = 480;
    private const BREAK_MAX = 900;

    // تأخير إضافي عشوائي عند وجود صورة مرفقة بالطرد لمحاكاة رفع الصورة بشرياً (ثوانٍ)
    private const PHOTO_EXTRA_DELAY_MIN = 10;
    private const PHOTO_EXTRA_DELAY_MAX = 15;

    // إيقاع متوازن وآمن للحملات الجماعية (نحو 5 ساعات لـ 200 رقم: فاصل 55-95 ثانية + استراحة 5-9 دقائق كل 20 رسالة)
    private const CAMPAIGN_GAP_MIN = 55;
    private const CAMPAIGN_GAP_MAX = 95;
    private const CAMPAIGN_BREAK_EVERY = 20;
    private const CAMPAIGN_BREAK_MIN = 300;
    private const CAMPAIGN_BREAK_MAX = 540;

    public function __construct(protected WhatsAppService $whatsAppService) {}

    public static function statusCacheKey(int $officeId): string
    {
        return self::STATUS_CACHE_PREFIX . $officeId;
    }

    /**
     * نفس منطق المشروع: فقط القيمة الصريحة 'offline' تعني انقطاعاً، والقيمة الفارغة (null) تعامل كمتصل.
     */
    public function isOfficeOffline(int $officeId): bool
    {
        return Cache::get(self::statusCacheKey($officeId)) === 'offline';
    }

    public function markOfficeOffline(int $officeId): void
    {
        Cache::put(self::statusCacheKey($officeId), 'offline', now()->addMinutes(15));
    }

    public function markOfficeOnline(int $officeId): void
    {
        Cache::put(self::statusCacheKey($officeId), 'online', now()->addMinutes(15));
    }

    /**
     * تحديد مصير إشعار الواتساب لطرد جديد: جدولته أو إغلاقه فوراً.
     *
     * @return array{queued: bool, scheduled_at: ?Carbon, reason: ?string}
     */
    public function scheduleForParcel(Parcel $parcel, Office $office, bool $whatsappRequested = true): array
    {
        $reason = null;

        if (! $whatsappRequested) {
            $reason = 'not_requested';
        } elseif (! $this->whatsAppService->forOffice($office)->isConfigured()) {
            $reason = 'not_configured';
        } elseif ($this->isOfficeOffline((int) $office->id)) {
            // لا نكدّس الرسائل أثناء انقطاع الواتساب حتى لا تصل للعميل بعد أيام من استلامه الطرد
            $reason = 'offline';
        }

        if ($reason !== null) {
            $parcel->forceFill([
                'whatsapp_status'       => 'sent',
                'whatsapp_scheduled_at' => null,
            ])->save();

            return ['queued' => false, 'scheduled_at' => null, 'reason' => $reason];
        }

        $officeId = (int) $office->id;
        $hasPhoto = trim((string) ($parcel->photo_path ?? '')) !== '';

        $assign = function () use ($parcel, $officeId, $hasPhoto): Carbon {
            $scheduledAt = $this->nextSlotForOffice($officeId, (string) $parcel->id, $hasPhoto);

            $parcel->forceFill([
                'whatsapp_status'       => 'pending',
                'whatsapp_scheduled_at' => $scheduledAt,
            ])->save();

            return $scheduledAt;
        };

        try {
            // قفل لكل مكتب: الإدخال التدريجي يرسل عدة طلبات متزامنة، وبدون القفل قد يأخذ طردان نفس الموعد
            $scheduledAt = Cache::lock("wa_schedule_office_{$officeId}", 10)->block(5, $assign);
        } catch (LockTimeoutException $e) {
            Log::warning("WhatsAppQueueScheduler: lock timeout for office {$officeId}, scheduling without lock.");
            $scheduledAt = $assign();
        }

        return ['queued' => true, 'scheduled_at' => $scheduledAt, 'reason' => null];
    }

    /**
     * جدولة دفعة كبيرة من الطرود (مثلاً 100 طرد) دفعة واحدة داخل قفل واحد للمكتب
     * بنفس الفواصل العشوائية والاستراحات البشرية لمنع الحظر وبأعلى سرعة استجابة.
     *
     * @param  iterable<Parcel>  $parcels
     * @return array{queued_count: int, first_scheduled_at: ?Carbon, last_scheduled_at: ?Carbon, reason: ?string}
     */
    public function scheduleBatchForParcels(iterable $parcels, Office $office): array
    {
        $parcelList = [];
        foreach ($parcels as $parcel) {
            if ($parcel instanceof Parcel) {
                $parcelList[] = $parcel;
            }
        }

        if (empty($parcelList)) {
            return [
                'queued_count'       => 0,
                'first_scheduled_at' => null,
                'last_scheduled_at'  => null,
                'reason'             => 'empty',
            ];
        }

        $officeId = (int) $office->id;
        $reason = null;

        if (! $this->whatsAppService->forOffice($office)->isConfigured()) {
            $reason = 'not_configured';
        } elseif ($this->isOfficeOffline($officeId)) {
            $reason = 'offline';
        }

        if ($reason !== null) {
            foreach ($parcelList as $parcel) {
                $parcel->forceFill([
                    'whatsapp_status'       => 'sent',
                    'whatsapp_scheduled_at' => null,
                ])->save();
            }

            return [
                'queued_count'       => 0,
                'first_scheduled_at' => null,
                'last_scheduled_at'  => null,
                'reason'             => $reason,
            ];
        }

        $assignBatch = function () use ($parcelList, $officeId): array {
            $now = now();
            $excludeIds = array_map(fn (Parcel $p) => (string) $p->id, $parcelList);

            $upcoming = Parcel::query()
                ->where('office_id', $officeId)
                ->where('whatsapp_status', 'pending')
                ->where('whatsapp_scheduled_at', '>', $now)
                ->whereNotIn('id', $excludeIds);

            $lastScheduledRaw = (clone $upcoming)->max('whatsapp_scheduled_at');
            $queuedCount = (int) (clone $upcoming)->count();

            $cursor = $lastScheduledRaw ? Carbon::parse($lastScheduledRaw) : null;
            $firstAt = null;
            $lastAt = null;

            foreach ($parcelList as $parcel) {
                if ($cursor === null) {
                    $slot = $now->copy()->addSeconds(random_int(self::FIRST_MIN, self::FIRST_MAX));
                } else {
                    $slot = $cursor->copy()->addSeconds(random_int(self::GAP_MIN, self::GAP_MAX));
                    if ($queuedCount > 0 && $queuedCount % self::BREAK_EVERY === 0) {
                        $slot->addSeconds(random_int(self::BREAK_MIN, self::BREAK_MAX));
                    }
                }

                if (trim((string) ($parcel->photo_path ?? '')) !== '') {
                    $slot->addSeconds(random_int(self::PHOTO_EXTRA_DELAY_MIN, self::PHOTO_EXTRA_DELAY_MAX));
                }

                $parcel->forceFill([
                    'whatsapp_status'       => 'pending',
                    'whatsapp_scheduled_at' => $slot,
                ])->save();

                if ($firstAt === null) {
                    $firstAt = $slot->copy();
                }
                $lastAt = $slot->copy();
                $cursor = $slot;
                $queuedCount++;
            }

            return [
                'queued_count'       => count($parcelList),
                'first_scheduled_at' => $firstAt,
                'last_scheduled_at'  => $lastAt,
                'reason'             => null,
            ];
        };

        try {
            return Cache::lock("wa_schedule_office_{$officeId}", 15)->block(8, $assignBatch);
        } catch (LockTimeoutException $e) {
            Log::warning("WhatsAppQueueScheduler: batch lock timeout for office {$officeId}, scheduling without lock.");

            return $assignBatch();
        }
    }

    /**
     * جدولة دفعة أرقام لحملة الواتساب الإعلانية الثابتة في جدول bulk_whatsapp_messages المستقل
     * بنفس قفل المكتب الموحد لمنع تداخلها مع إشعارات الطرود في نفس الدقيقة.
     *
     * @param  array<int, string>  $phones
     * @return array{queued_count: int, first_scheduled_at: ?Carbon, last_scheduled_at: ?Carbon, reason: ?string}
     */
    public function scheduleCampaignPhones(array $phones, Office $office): array
    {
        if (empty($phones)) {
            return [
                'queued_count'       => 0,
                'first_scheduled_at' => null,
                'last_scheduled_at'  => null,
                'reason'             => 'empty',
            ];
        }

        $officeId = (int) $office->id;

        if (! $this->whatsAppService->forOffice($office)->isConfigured()) {
            return [
                'queued_count'       => 0,
                'first_scheduled_at' => null,
                'last_scheduled_at'  => null,
                'reason'             => 'not_configured',
            ];
        }

        if ($this->isOfficeOffline($officeId)) {
            return [
                'queued_count'       => 0,
                'first_scheduled_at' => null,
                'last_scheduled_at'  => null,
                'reason'             => 'offline',
            ];
        }

        $assignCampaign = function () use ($phones, $officeId): array {
            $now = now();

            $lastParcelRaw = Parcel::query()
                ->where('office_id', $officeId)
                ->where('whatsapp_status', 'pending')
                ->where('whatsapp_scheduled_at', '>', $now)
                ->max('whatsapp_scheduled_at');

            $parcelPendingCount = (int) Parcel::query()
                ->where('office_id', $officeId)
                ->where('whatsapp_status', 'pending')
                ->where('whatsapp_scheduled_at', '>', $now)
                ->count();

            $lastCampaignRaw = BulkWhatsAppMessage::query()
                ->where('office_id', $officeId)
                ->where('status', 'pending')
                ->where('scheduled_at', '>', $now)
                ->max('scheduled_at');

            $campaignPendingCount = (int) BulkWhatsAppMessage::query()
                ->where('office_id', $officeId)
                ->where('status', 'pending')
                ->where('scheduled_at', '>', $now)
                ->count();

            $cursor = null;
            if ($lastParcelRaw && $lastCampaignRaw) {
                $pTime = Carbon::parse($lastParcelRaw);
                $cTime = Carbon::parse($lastCampaignRaw);
                $cursor = $pTime->greaterThan($cTime) ? $pTime : $cTime;
            } elseif ($lastParcelRaw) {
                $cursor = Carbon::parse($lastParcelRaw);
            } elseif ($lastCampaignRaw) {
                $cursor = Carbon::parse($lastCampaignRaw);
            }

            $queuedCount = $parcelPendingCount + $campaignPendingCount;
            $firstAt = null;
            $lastAt = null;
            $rows = [];

            foreach ($phones as $phone) {
                if ($cursor === null) {
                    $slot = $now->copy()->addSeconds(random_int(25, 50));
                } else {
                    $slot = $cursor->copy()->addSeconds(random_int(self::CAMPAIGN_GAP_MIN, self::CAMPAIGN_GAP_MAX));
                    if ($queuedCount > 0 && $queuedCount % self::CAMPAIGN_BREAK_EVERY === 0) {
                        $slot->addSeconds(random_int(self::CAMPAIGN_BREAK_MIN, self::CAMPAIGN_BREAK_MAX));
                    }
                }

                $rows[] = [
                    'office_id'       => $officeId,
                    'recipient_phone' => $phone,
                    'status'          => 'pending',
                    'scheduled_at'    => $slot->toDateTimeString(),
                    'sent_at'         => null,
                    'error_message'   => null,
                    'created_at'      => $now->toDateTimeString(),
                    'updated_at'      => $now->toDateTimeString(),
                ];

                if ($firstAt === null) {
                    $firstAt = $slot->copy();
                }
                $lastAt = $slot->copy();
                $cursor = $slot;
                $queuedCount++;
            }

            foreach (array_chunk($rows, 100) as $chunk) {
                BulkWhatsAppMessage::insert($chunk);
            }

            return [
                'queued_count'       => count($rows),
                'first_scheduled_at' => $firstAt,
                'last_scheduled_at'  => $lastAt,
                'reason'             => null,
            ];
        };

        try {
            return Cache::lock("wa_schedule_office_{$officeId}", 15)->block(8, $assignCampaign);
        } catch (LockTimeoutException $e) {
            Log::warning("WhatsAppQueueScheduler: campaign lock timeout for office {$officeId}, scheduling without lock.");

            return $assignCampaign();
        }
    }

    /**
     * حساب الموعد التالي في طابور المكتب (يراعي طابور الطرود وطابور الحملة معاً لمنع التزاحم).
     */
    private function nextSlotForOffice(int $officeId, string $excludeParcelId, bool $hasPhoto = false): Carbon
    {
        $now = now();

        $upcoming = Parcel::query()
            ->where('office_id', $officeId)
            ->where('whatsapp_status', 'pending')
            ->where('whatsapp_scheduled_at', '>', $now)
            ->where('id', '!=', $excludeParcelId);

        $lastParcelScheduled = (clone $upcoming)->max('whatsapp_scheduled_at');
        $queuedCount = (int) (clone $upcoming)->count();

        $lastCampaignScheduled = null;
        if (Schema::hasTable('bulk_whatsapp_messages')) {
            $campaignUpcoming = BulkWhatsAppMessage::query()
                ->where('office_id', $officeId)
                ->where('status', 'pending')
                ->where('scheduled_at', '>', $now);
            $lastCampaignScheduled = (clone $campaignUpcoming)->max('scheduled_at');
            $queuedCount += (int) (clone $campaignUpcoming)->count();
        }

        $lastScheduled = null;
        if ($lastParcelScheduled && $lastCampaignScheduled) {
            $pTime = Carbon::parse($lastParcelScheduled);
            $cTime = Carbon::parse($lastCampaignScheduled);
            $lastScheduled = $pTime->greaterThan($cTime) ? $pTime : $cTime;
        } elseif ($lastParcelScheduled) {
            $lastScheduled = Carbon::parse($lastParcelScheduled);
        } elseif ($lastCampaignScheduled) {
            $lastScheduled = Carbon::parse($lastCampaignScheduled);
        }

        if (! $lastScheduled) {
            $slot = $now->copy()->addSeconds(random_int(self::FIRST_MIN, self::FIRST_MAX));
        } else {
            $slot = $lastScheduled->copy()->addSeconds(random_int(self::GAP_MIN, self::GAP_MAX));

            // استراحة بشرية بعد كل 15 رسالة متتالية في طابور المكتب لكسر النمط الآلي
            if ($queuedCount > 0 && $queuedCount % self::BREAK_EVERY === 0) {
                $slot->addSeconds(random_int(self::BREAK_MIN, self::BREAK_MAX));
            }
        }

        if ($hasPhoto) {
            $slot->addSeconds(random_int(self::PHOTO_EXTRA_DELAY_MIN, self::PHOTO_EXTRA_DELAY_MAX));
        }

        return $slot;
    }
}

