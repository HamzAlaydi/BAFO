<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services\EInvoicing;

use App\Modules\Billing\Models\Invoice;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;

/**
 * The ZATCA QR payload of phase 1 (generation): base64 of TLV records (one byte tag, one byte
 * length counted in UTF-8 bytes, the UTF-8 value). ARCHITECTURE §13.7 uses tags 1–5:
 *
 *   1 seller name · 2 seller VAT number · 3 invoice timestamp (ISO 8601, UTC `Z`)
 *   4 invoice total incl. VAT (decimal string) · 5 VAT total (decimal string)
 *
 * Reference vector: "Bobs Records", 310122393500003, 2022-04-25T15:30:00Z, 1000.00, 150.00 →
 * `AQxCb2JzIFJlY29yZHMCDzMxMDEyMjM5MzUwMDAwMwMUMjAyMi0wNC0yNVQxNTozMDowMFoEBzEwMDAuMDAFBjE1MC4wMA==`.
 */
final class ZatcaQr
{
    /**
     * The tags 1–5 payload of an invoice, from its seller snapshot and amounts. The seller name
     * is the Arabic one (the VAT-registered name), the English one when it is empty.
     */
    public static function forInvoice(Invoice $invoice): string
    {
        return self::encode([
            1 => SellerProfile::name($invoice->seller_snapshot),
            2 => SellerProfile::vatNumber($invoice->seller_snapshot),
            3 => self::timestamp($invoice->issued_at),
            4 => self::amount($invoice->total_minor),
            5 => self::amount($invoice->vat_minor),
        ]);
    }

    /**
     * @param  array<int, string>  $fields  tag → value
     */
    public static function encode(array $fields): string
    {
        ksort($fields);
        $binary = '';

        foreach ($fields as $tag => $value) {
            $length = strlen($value);

            if ($tag < 1 || $tag > 255 || $length > 255) {
                throw new InvalidArgumentException("TLV field {$tag} is out of range.");
            }

            $binary .= chr($tag).chr($length).$value;
        }

        return base64_encode($binary);
    }

    /**
     * @return array<int, string> tag → value
     */
    public static function decode(string $payload): array
    {
        $binary = base64_decode($payload, true);

        if ($binary === false) {
            throw new InvalidArgumentException('The QR payload is not base64.');
        }

        $fields = [];
        $offset = 0;
        $size = strlen($binary);

        while ($offset + 2 <= $size) {
            $tag = ord($binary[$offset]);
            $length = ord($binary[$offset + 1]);
            $fields[$tag] = substr($binary, $offset + 2, $length);
            $offset += 2 + $length;
        }

        return $fields;
    }

    /**
     * Tag 3: ISO 8601 in UTC with a `Z`, to the second: 2022-04-25T15:30:00Z.
     */
    public static function timestamp(DateTimeInterface $time): string
    {
        $utc = DateTimeImmutable::createFromInterface($time)->setTimezone(new DateTimeZone('UTC'));

        return $utc->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * Halalas as a decimal string with two places: 172500 → "1725.00".
     */
    public static function amount(int $minor): string
    {
        $sign = $minor < 0 ? '-' : '';
        $absolute = abs($minor);

        return $sign.intdiv($absolute, 100).'.'.str_pad((string) ($absolute % 100), 2, '0', STR_PAD_LEFT);
    }
}
