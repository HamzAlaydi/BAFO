<?php

declare(strict_types=1);

namespace App\Support\Phone;

/**
 * Saudi mobile numbers in E.164 (`+9665XXXXXXXX`, CONVENTIONS §9). Local forms people type or
 * keep in spreadsheets are normalised (FEEDBACK_R1 §10.4, §11.2):
 *
 *   05XXXXXXXX, 5XXXXXXXX, 9665XXXXXXXX, 009665XXXXXXXX, +966 5X XXX XXXX  →  +9665XXXXXXXX
 *
 * Anything else is returned trimmed and unchanged, so the format rule reports it.
 */
final class SaudiPhone
{
    public const string PATTERN = '/^\+9665\d{8}$/';

    public static function normalize(?string $phone): ?string
    {
        if ($phone === null) {
            return null;
        }

        $trimmed = trim($phone);

        if ($trimmed === '') {
            return null;
        }

        $digits = preg_replace('/[\s\-().]/', '', $trimmed) ?? $trimmed;
        $digits = (string) preg_replace('/^(\+|00)/', '', $digits);

        return match (true) {
            preg_match('/^9665\d{8}$/', $digits) === 1 => '+'.$digits,
            preg_match('/^05\d{8}$/', $digits) === 1 => '+966'.substr($digits, 1),
            preg_match('/^5\d{8}$/', $digits) === 1 => '+966'.$digits,
            default => $trimmed,
        };
    }

    public static function isValid(?string $phone): bool
    {
        return $phone !== null && preg_match(self::PATTERN, $phone) === 1;
    }
}
