<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Single images (company logos, profile pictures) kept on the media disk.
 */
class MediaStorage
{
    /**
     * Validation rules shared by every single-image upload.
     *
     * @return list<string>
     */
    public static function imageRules(): array
    {
        return ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048', 'dimensions:min_width=64,min_height=64,max_width=4000,max_height=4000'];
    }

    /**
     * Store the upload under the folder and delete the file it replaces. Returns the new path.
     */
    public static function replace(UploadedFile $file, string $folder, ?string $previousPath): string
    {
        $path = $file->storeAs(
            $folder,
            Str::uuid()->toString().'.'.$file->extension(),
            ['disk' => self::disk(), 'visibility' => 'public'],
        );

        self::delete($previousPath);

        return $path;
    }

    /**
     * Public address of a stored image, or null when there is none.
     */
    public static function url(?string $path): ?string
    {
        return $path ? Storage::disk(self::disk())->url($path) : null;
    }

    public static function delete(?string $path): void
    {
        if ($path) {
            Storage::disk(self::disk())->delete($path);
        }
    }

    private static function disk(): string
    {
        return config('filesystems.media_disk');
    }
}
