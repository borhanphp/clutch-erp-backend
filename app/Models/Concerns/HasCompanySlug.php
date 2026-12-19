<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Gives a company-scoped model a URL slug that is unique within its company.
 *
 * A blank slug is generated from the name when the model is saved.
 */
trait HasCompanySlug
{
    public static function bootHasCompanySlug(): void
    {
        static::saving(function (Model $model): void {
            if (blank($model->slug)) {
                $model->slug = static::uniqueSlug((string) $model->name, (int) $model->company_id, $model->getKey());
            } else {
                $model->slug = Str::slug($model->slug);
            }
        });
    }

    public static function uniqueSlug(string $name, int $companyId, mixed $ignoreId = null): string
    {
        $base = Str::limit(Str::slug($name), 80, '') ?: 'item';
        $slug = $base;

        for ($suffix = 2; static::slugTaken($slug, $companyId, $ignoreId); $suffix++) {
            $slug = "{$base}-{$suffix}";
        }

        return $slug;
    }

    private static function slugTaken(string $slug, int $companyId, mixed $ignoreId): bool
    {
        return static::query()
            ->where('company_id', $companyId)
            ->where('slug', $slug)
            ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
            ->exists();
    }
}
