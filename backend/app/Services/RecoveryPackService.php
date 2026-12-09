<?php

namespace App\Services;

use App\Mail\RecoveryPackMail;
use App\Models\Equipment;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\RecoveryPack;
use App\Models\Setting;
use App\Models\StockItem;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;
use ZipArchive;

class RecoveryPackService
{
    public function calculateEstimate(): array
    {
        $equipment = Equipment::all();
        $stock = StockItem::all();

        $equipTotal = $equipment->sum(fn ($e) => ($e->value ?? 0) * $e->quantity);
        $stockTotal = $stock->sum(fn ($s) => ($s->unit_cost ?? 0) * $s->quantity);

        $unvaluedEquip = $equipment->whereNull('value')->pluck('name')->map(fn ($n) => "$n (Equipment)")->all();
        $unvaluedStock = $stock->whereNull('unit_cost')->pluck('name')->map(fn ($n) => "$n (Stock)")->all();
        $unvalued = array_values(array_merge($unvaluedEquip, $unvaluedStock));

        return [
            'equipment_total' => $equipTotal,
            'stock_total' => $stockTotal,
            'rebuild_estimate' => $equipTotal + $stockTotal,
            'unvalued_items' => $unvalued,
        ];
    }

    public function generatePack(string $type = 'manual', bool $sendEmail = false): RecoveryPack
    {
        $equipment = Equipment::all();
        $stock = StockItem::all();
        $menu = MenuItem::where('is_active', true)->get();

        $orders30d = Order::whereNull('void_reason')
            ->where('created_at', '>=', now()->subDays(30))
            ->orderBy('created_at')
            ->get();

        $dailyBreakdown = $orders30d->groupBy(fn ($o) => $o->created_at->format('Y-m-d'))
            ->map(fn ($group, $date) => [
                'date' => $date,
                'orders' => $group->count(),
                'cash' => $group->where('payment_method', 'cash')->sum('total'),
                'gcash' => $group->where('payment_method', 'gcash')->sum('total'),
                'total' => $group->sum('total'),
            ])->values()->all();

        $sales30dCount = $orders30d->count();
        $sales30dTotal = $orders30d->sum('total');
        $estimateData = $this->calculateEstimate();
        $rebuildEstimate = $estimateData['rebuild_estimate'];
        $unvaluedItems = $estimateData['unvalued_items'];

        $encryptedPass = Setting::where('setting_key', 'pack_password')->value('value');
        if (! $encryptedPass) {
            throw new RuntimeException('Recovery Pack password is not configured.');
        }
        $plainPassword = Crypt::decryptString($encryptedPass);

        $workingDirectory = storage_path('app/recovery_packs');
        File::ensureDirectoryExists($workingDirectory);
        $tempPdf = $workingDirectory.'/temp_'.uniqid().'.pdf';
        $fileName = 'DwellCoffee_RecoveryPack_'.now()->format('Ymd_His').'.zip';
        $relativePath = 'recovery_packs/'.$fileName;
        $fullZipPath = $workingDirectory.'/'.$fileName;

        try {
            Pdf::loadView('pdf.recovery_pack', compact(
                'equipment',
                'stock',
                'menu',
                'dailyBreakdown',
                'sales30dCount',
                'sales30dTotal',
                'rebuildEstimate',
                'unvaluedItems'
            ))->save($tempPdf);

            $photosOmitted = false;
            $maxBytes = 10 * 1024 * 1024;
            $runningSize = filesize($tempPdf);
            if ($runningSize === false) {
                throw new RuntimeException('Unable to read the generated Recovery Pack PDF.');
            }

            $zip = new ZipArchive;
            if ($zip->open($fullZipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Unable to create the Recovery Pack ZIP.');
            }

            $zipOpened = true;
            try {
                if (! $zip->setPassword($plainPassword)) {
                    throw new RuntimeException('Unable to set the Recovery Pack password.');
                }

                if (
                    ! $zip->addFile($tempPdf, 'DwellCoffee_Recovery_Summary.pdf')
                    || ! $zip->setEncryptionName('DwellCoffee_Recovery_Summary.pdf', ZipArchive::EM_AES_256)
                ) {
                    throw new RuntimeException('Unable to add the PDF to the Recovery Pack ZIP.');
                }

                foreach ($equipment as $eq) {
                    if (! $eq->photo_path) {
                        continue;
                    }

                    $photoFullPath = storage_path('app/public/'.$eq->photo_path);
                    if (! is_file($photoFullPath)) {
                        $photosOmitted = true;

                        continue;
                    }

                    $photoSize = filesize($photoFullPath);
                    if ($photoSize === false) {
                        $photosOmitted = true;

                        continue;
                    }

                    if ($runningSize + $photoSize <= $maxBytes) {
                        $entryName = 'equipment_photos/'.basename($eq->photo_path);
                        if (
                            ! $zip->addFile($photoFullPath, $entryName)
                            || ! $zip->setEncryptionName($entryName, ZipArchive::EM_AES_256)
                        ) {
                            throw new RuntimeException('Unable to add an equipment photo to the Recovery Pack ZIP.');
                        }
                        $runningSize += $photoSize;
                    } else {
                        $photosOmitted = true;
                    }
                }

                if (! $zip->close()) {
                    throw new RuntimeException('Unable to finish the Recovery Pack ZIP.');
                }
                $zipOpened = false;
            } finally {
                if ($zipOpened) {
                    $zip->close();
                }
            }

            $size = filesize($fullZipPath);
            $checksum = hash_file('sha256', $fullZipPath);
            if ($size === false || $checksum === false) {
                throw new RuntimeException('Unable to verify the generated Recovery Pack ZIP.');
            }

            $zipStream = fopen($fullZipPath, 'r');
            if ($zipStream === false) {
                throw new RuntimeException('Unable to read the generated Recovery Pack ZIP.');
            }

            try {
                $uploaded = Storage::put($relativePath, $zipStream);
            } finally {
                fclose($zipStream);
            }

            if (! $uploaded) {
                throw new RuntimeException('Unable to store the Recovery Pack.');
            }

            $pack = RecoveryPack::create([
                'type' => $type,
                'size' => $size,
                'status' => 'generated',
                'attempts' => 0,
                'photos_omitted' => $photosOmitted,
                'file_ref' => $relativePath,
                'checksum' => $checksum,
            ]);
        } finally {
            File::delete([$tempPdf, $fullZipPath]);
        }

        if ($sendEmail) {
            $this->sendPackWithRetry($pack);
        }

        return $pack->fresh();
    }

    public function sendPackWithRetry(RecoveryPack $pack): RecoveryPack
    {
        $ownerEmail = Setting::where('setting_key', 'owner_email')->value('value');
        if (! $ownerEmail) {
            $pack->update(['status' => 'failed', 'attempts' => 0, 'error_message' => 'No owner email configured.']);

            return $pack;
        }

        if (config('mail.default') !== 'brevo' || ! filled(config('mail.mailers.brevo.key'))) {
            $pack->update([
                'status' => 'failed',
                'attempts' => 0,
                'error_message' => 'Brevo is not configured. Set MAIL_MAILER=brevo and BREVO_API_KEY.',
            ]);

            return $pack;
        }

        $lastError = null;
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            try {
                Mail::to($ownerEmail)->send(new RecoveryPackMail($pack));
                $pack->update(['status' => 'emailed', 'attempts' => $attempt, 'error_message' => null]);

                return $pack;
            } catch (Throwable $e) {
                $lastError = $e->getMessage();
                Log::warning('Recovery Pack email attempt failed.', [
                    'recovery_pack_id' => $pack->id,
                    'attempt' => $attempt,
                    'exception' => $e,
                ]);

                if ($attempt < 3) {
                    sleep(2 ** ($attempt - 1));
                }
            }
        }

        $pack->update(['status' => 'failed', 'attempts' => 3, 'error_message' => $lastError]);

        return $pack;
    }
}
