<?php

namespace App\Services;

use App\Jobs\GenerateFilerPreview;
use App\Models\FilerFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class FilerPreviewService
{
    public function __construct(private readonly OfficePdfConverter $office) {}

    public function supported(FilerFile $file): bool
    {
        return in_array(strtolower(pathinfo($file->name, PATHINFO_EXTENSION)), ['doc', 'docx', 'xls', 'xlsx', 'odt', 'ods', 'rtf'], true);
    }

    public function available(): bool
    {
        return $this->office->available();
    }

    public function path(FilerFile $file): string
    {
        return $file->scope_id.'/'.$file->id.'/preview.pdf';
    }

    public function status(FilerFile $file): string
    {
        if (! $this->supported($file)) {
            return 'unsupported';
        }
        if ($file->preview_status === 'ready' && Storage::disk($file->disk)->exists($this->path($file))) {
            return 'ready';
        }
        if (! $this->available()) {
            return 'unavailable';
        }
        if ($file->preview_status === 'pending' && $file->preview_requested_at?->lt(now()->subMinutes(5))) {
            return 'failed';
        }

        return $file->preview_status === 'ready' ? 'idle' : ($file->preview_status ?? 'idle');
    }

    public function request(FilerFile $file): string
    {
        return DB::transaction(function () use ($file): string {
            $locked = FilerFile::query()->lockForUpdate()->findOrFail($file->id);
            $status = $this->status($locked);
            if (! in_array($status, ['idle', 'failed'], true)) {
                return $status;
            }
            $locked->forceFill(['preview_status' => 'pending', 'preview_requested_at' => now()])->save();
            GenerateFilerPreview::dispatch($file->id)
                ->onConnection(config('filer.preview_connection'))->onQueue('filer-preview')->afterCommit();

            return 'pending';
        });
    }

    public function convert(FilerFile $file): void
    {
        if (! $this->available() || ! $this->supported($file)) {
            throw new RuntimeException('Office preview converter unavailable.');
        }
        $disk = Storage::disk($file->disk);
        $work = '.preview-work/'.Str::ulid();
        $disk->makeDirectory($work.'/profile/user');
        try {
            $space = disk_free_space($disk->path($work));
            if ($space === false || $space < config('filer.reserve_bytes') + config('filer.preview_max_bytes') + $file->size) {
                throw new RuntimeException('Insufficient preview storage.');
            }
            $extension = strtolower(pathinfo($file->name, PATHINFO_EXTENSION));
            if (! $disk->copy($file->path, $work.'/source.'.$extension)) {
                throw new RuntimeException('Preview source unavailable.');
            }
            ($this->office ?? new OfficePdfConverter)->convert($disk->path($work), $extension);
            $pdf = $work.'/source.pdf';
            DB::transaction(function () use ($file, $disk, $pdf): void {
                $current = FilerFile::query()->lockForUpdate()->find($file->id);
                if ($current === null) {
                    return;
                }
                if (! $disk->move($pdf, $this->path($current))) {
                    throw new RuntimeException('Cannot save preview.');
                }
                $current->forceFill(['preview_status' => 'ready'])->save();
            });
        } finally {
            $disk->deleteDirectory($work);
        }
    }
}
