<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\Organization;
use App\Models\ProductImage;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

#[Signature('media:move {--from=public : The disk the images are on now}')]
#[Description('Copy uploaded images (product photos, logos, profile pictures) to the media disk, e.g. after switching MEDIA_DISK to r2')]
class MoveMedia extends Command
{
    public function handle(): int
    {
        $from = (string) $this->option('from');
        $to = (string) config('filesystems.media_disk');

        if ($from === $to) {
            $this->components->error("MEDIA_DISK is already \"{$to}\". Set it to the new disk first, e.g. MEDIA_DISK=r2.");

            return self::FAILURE;
        }

        $source = Storage::disk($from);
        $target = Storage::disk($to);
        $copied = 0;
        $missing = [];

        foreach ($this->paths($from) as $path) {
            if ($target->exists($path)) {
                continue;
            }
            if (! $source->exists($path)) {
                $missing[] = $path;

                continue;
            }

            $target->writeStream($path, $source->readStream($path));
            $copied++;
        }

        $moved = ProductImage::query()->where('disk', $from)->update(['disk' => $to]);

        $this->components->info("Copied {$copied} files from \"{$from}\" to \"{$to}\"; {$moved} product photos now point at \"{$to}\".");

        if ($missing !== []) {
            $this->components->warn(count($missing).' images were already missing on "'.$from.'" and need uploading again:');
            $this->components->bulletList($missing);
        }

        $this->line('The originals were left on "'.$from.'". Delete them once the images show correctly.');

        return self::SUCCESS;
    }

    /**
     * Every stored image the database refers to.
     *
     * @return list<string>
     */
    private function paths(string $from): array
    {
        return collect()
            ->merge(ProductImage::query()->where('disk', $from)->pluck('path'))
            ->merge(Company::query()->whereNotNull('logo_path')->pluck('logo_path'))
            ->merge(Organization::query()->whereNotNull('logo_path')->pluck('logo_path'))
            ->merge(User::query()->whereNotNull('avatar_path')->pluck('avatar_path'))
            ->unique()
            ->values()
            ->all();
    }
}
