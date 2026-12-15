<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['company_id', 'type', 'next_number'])]
class DocumentSequence extends Model
{
    public $timestamps = false;

    /**
     * Reserve the next number for a document type, e.g. PO-000042.
     * Must be called inside a transaction so the row lock is held until commit.
     */
    public static function next(int $companyId, string $prefix): string
    {
        $sequence = self::query()
            ->where('company_id', $companyId)
            ->where('type', $prefix)
            ->lockForUpdate()
            ->first();

        if ($sequence === null) {
            $sequence = self::query()->create(['company_id' => $companyId, 'type' => $prefix, 'next_number' => 1]);
        }

        $number = $sequence->next_number;
        $sequence->increment('next_number');

        return sprintf('%s-%06d', $prefix, $number);
    }
}
