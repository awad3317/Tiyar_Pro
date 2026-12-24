<?php

namespace App\Console\Commands;

use App\Enums\ParcelStatus;
use App\Models\Office;
use App\Models\Parcel;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class CleanupParcelPhotos extends Command
{
    protected $signature = 'parcels:cleanup-photos';

    protected $description = 'حذف صور الطرود المسلمة/المرتجعة بعد 3 أيام أو المتجاوزة لمدة الاحتفاظ المحددة للمكتب وتنظيف المجلدات الشهرية الفارغة';

    public function handle(): int
    {
        $disk = Storage::disk('public');
        $deletedFiles = 0;
        $clearedParcels = 0;

        // 1. الطرود المسلمة أو المرتجعة التي مضى على updated_at أكثر من 3 أيام ولها photo_path
        $deliveredCutoff = now()->subDays(3);

        Parcel::query()
            ->select(['id', 'photo_path'])
            ->whereNotNull('photo_path')
            ->where('photo_path', '!=', '')
            ->whereIn('status', [ParcelStatus::Delivered->value, ParcelStatus::Returned->value])
            ->where('updated_at', '<', $deliveredCutoff)
            ->chunkById(200, function ($parcels) use ($disk, &$deletedFiles, &$clearedParcels): void {
                $this->purgeChunk($parcels, $disk, $deletedFiles, $clearedParcels);
            });

        // 2. أي طرد مضى على created_at أكثر من مدة الاحتفاظ الخاصة بالمكتب (retention_days، الافتراضي 14 يوماً)
        $officeIds = Parcel::query()
            ->whereNotNull('photo_path')
            ->where('photo_path', '!=', '')
            ->distinct()
            ->pluck('office_id');

        if ($officeIds->isNotEmpty()) {
            $offices = Office::query()
                ->whereIn('id', $officeIds)
                ->get()
                ->keyBy('id');

            foreach ($officeIds as $officeId) {
                $office = $offices->get($officeId);
                $configuredDays = (int) ($office?->getFeatureConfig('parcel_photo', 'retention_days', 14) ?? 14);
                $retentionDays = $configuredDays > 0 ? $configuredDays : 14;
                $retentionCutoff = now()->subDays($retentionDays);

                Parcel::query()
                    ->select(['id', 'photo_path'])
                    ->where('office_id', $officeId)
                    ->whereNotNull('photo_path')
                    ->where('photo_path', '!=', '')
                    ->where('created_at', '<', $retentionCutoff)
                    ->chunkById(200, function ($parcels) use ($disk, &$deletedFiles, &$clearedParcels): void {
                        $this->purgeChunk($parcels, $disk, $deletedFiles, $clearedParcels);
                    });
            }
        }

        // 3. حذف المجلدات الشهرية الفارغة داخل parcels/office_*
        $removedDirs = 0;
        if ($disk->exists('parcels')) {
            foreach ($disk->directories('parcels') as $officeDir) {
                if (! str_starts_with(basename($officeDir), 'office_')) {
                    continue;
                }

                foreach ($disk->directories($officeDir) as $monthDir) {
                    if (empty($disk->files($monthDir)) && empty($disk->directories($monthDir))) {
                        $disk->deleteDirectory($monthDir);
                        $removedDirs++;
                    }
                }
            }
        }

        $this->info("Cleaned {$clearedParcels} parcel record(s), deleted {$deletedFiles} photo file(s), removed {$removedDirs} empty monthly director(ies).");

        if ($clearedParcels > 0 || $removedDirs > 0) {
            Log::info('parcels:cleanup-photos completed', [
                'cleared_parcels' => $clearedParcels,
                'deleted_files'   => $deletedFiles,
                'removed_dirs'    => $removedDirs,
            ]);
        }

        return self::SUCCESS;
    }

    private function purgeChunk($parcels, $disk, int &$deletedFiles, int &$clearedParcels): void
    {
        $ids = [];

        foreach ($parcels as $parcel) {
            $path = trim((string) $parcel->photo_path);
            if ($path !== '' && $disk->exists($path)) {
                $disk->delete($path);
                $deletedFiles++;
            }
            $ids[] = $parcel->id;
        }

        if (! empty($ids)) {
            DB::table('parcels')->whereIn('id', $ids)->update(['photo_path' => null]);
            $clearedParcels += count($ids);
        }
    }
}
