<?php

namespace App\Support;

use App\Models\Product;

/**
 * In-store barcodes for products that arrive without one.
 *
 * They are EAN-13 numbers starting with 2: GS1 keeps the 20–29 prefixes for codes used inside
 * a shop, so they can never clash with a manufacturer's barcode.
 */
class Barcode
{
    /**
     * A fresh in-store EAN-13 that no product of the company uses yet.
     */
    public static function nextInStore(int $companyId): string
    {
        do {
            $body = '2'.str_pad((string) random_int(0, 99_999_999_999), 11, '0', STR_PAD_LEFT);
            $barcode = $body.self::ean13CheckDigit($body);
        } while (Product::query()->forCompany($companyId)->where('barcode', $barcode)->exists());

        return $barcode;
    }

    /**
     * The check digit for the first twelve digits of an EAN-13.
     */
    public static function ean13CheckDigit(string $twelveDigits): int
    {
        $sum = 0;

        foreach (str_split($twelveDigits) as $index => $digit) {
            $sum += (int) $digit * ($index % 2 === 0 ? 1 : 3);
        }

        return (10 - $sum % 10) % 10;
    }
}
