<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services\EInvoicing;

/**
 * The seller of the tax invoices (`invoices.seller_snapshot`, from `bafo.billing.seller`, env
 * SELLER_*) and the checks a driver runs before it issues a tax invoice with it.
 *
 * A tax invoice without the seller's name, address or VAT number (the elements a tax invoice
 * must carry), or with the shipped placeholders in production, would be misleading: `problems()`
 * names what is wrong, and the driver holds the invoice as `pending` instead of issuing it.
 * The English name and the CR number are optional on a tax invoice (empty: the PDF prints the
 * Arabic name, and no CR number), but their placeholders are refused in production too.
 */
final class SellerProfile
{
    /** The shipped defaults of config/.env.example: never valid on a production tax invoice. */
    public const string PLACEHOLDER_NAME = 'BAFO (placeholder)';

    public const string PLACEHOLDER_VAT_NUMBER = '300000000000003';

    public const string PLACEHOLDER_CR_NUMBER = '0000000000';

    public const string PLACEHOLDER_ADDRESS = 'Riyadh, Saudi Arabia (placeholder)';

    /** A Saudi VAT registration number: 15 digits, starting and ending with 3. */
    public const string VAT_NUMBER_PATTERN = '/^3\d{13}3$/';

    public const string NAME_MISSING = 'seller_name_missing';

    public const string NAME_TOO_LONG = 'seller_name_too_long';

    public const string NAME_EN_PLACEHOLDER = 'seller_name_en_placeholder';

    public const string VAT_MISSING = 'seller_vat_missing';

    public const string VAT_INVALID = 'seller_vat_invalid';

    public const string ADDRESS_MISSING = 'seller_address_missing';

    public const string CR_PLACEHOLDER = 'seller_cr_placeholder';

    /**
     * What prevents a tax invoice with this seller, as codes (empty when it can be issued).
     *
     * @param  array<string, mixed>  $seller
     * @return list<string>
     */
    public static function problems(array $seller, bool $production): array
    {
        $problems = [];
        $name = self::name($seller);
        $vat = self::vatNumber($seller);

        if ($name === '' || ($production && $name === self::PLACEHOLDER_NAME)) {
            $problems[] = self::NAME_MISSING;
        } elseif (strlen($name) > 255) {
            // The QR TLV length is one byte (UTF-8 bytes).
            $problems[] = self::NAME_TOO_LONG;
        }

        // The English name is printed on the PDF even when the QR carries the Arabic one.
        if ($production && self::string($seller['name_en'] ?? null) === self::PLACEHOLDER_NAME) {
            $problems[] = self::NAME_EN_PLACEHOLDER;
        }

        if ($vat === '' || ($production && $vat === self::PLACEHOLDER_VAT_NUMBER)) {
            $problems[] = self::VAT_MISSING;
        } elseif (preg_match(self::VAT_NUMBER_PATTERN, $vat) !== 1) {
            $problems[] = self::VAT_INVALID;
        }

        $address = self::string($seller['address'] ?? null);

        if ($address === '' || ($production && $address === self::PLACEHOLDER_ADDRESS)) {
            $problems[] = self::ADDRESS_MISSING;
        }

        if ($production && self::string($seller['cr_number'] ?? null) === self::PLACEHOLDER_CR_NUMBER) {
            $problems[] = self::CR_PLACEHOLDER;
        }

        return $problems;
    }

    /**
     * The held-invoice message stored in `einvoice_last_error` (app locale, Arabic in production).
     *
     * @param  list<string>  $problems
     */
    public static function describe(array $problems): string
    {
        return implode(' ', array_map(static function (string $problem): string {
            $message = __('billing.einvoicing.held.'.$problem);

            return is_string($message) ? $message : $problem;
        }, $problems));
    }

    /**
     * The QR seller name (tag 1) and the Arabic column of the PDF: the Arabic name, else the
     * English one.
     *
     * @param  array<string, mixed>  $seller
     */
    public static function name(array $seller): string
    {
        $arabic = self::string($seller['name_ar'] ?? null);

        return $arabic !== '' ? $arabic : self::string($seller['name_en'] ?? null);
    }

    /**
     * The name of the English column of the PDF: the English name, else the Arabic one.
     *
     * @param  array<string, mixed>  $seller
     */
    public static function englishName(array $seller): string
    {
        $english = self::string($seller['name_en'] ?? null);

        return $english !== '' ? $english : self::string($seller['name_ar'] ?? null);
    }

    /**
     * @param  array<string, mixed>  $seller
     */
    public static function vatNumber(array $seller): string
    {
        return self::string($seller['vat_number'] ?? null);
    }

    private static function string(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }
}
