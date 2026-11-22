<?php

declare(strict_types=1);

use App\Modules\Billing\Services\EInvoicing\SellerProfile;
use App\Modules\Billing\Services\EInvoicing\ZatcaQr;

it('encodes the ZATCA TLV fields as base64 and decodes them back', function () {
    $fields = [
        1 => 'بافو',
        2 => '300000000000003',
        3 => '2026-10-01T09:00:00Z',
        4 => '1725.00',
        5 => '225.00',
    ];

    $payload = ZatcaQr::encode($fields);
    $binary = base64_decode($payload, true);

    expect($binary)->not->toBeFalse()
        ->and(ord($binary[0]))->toBe(1)
        ->and(ord($binary[1]))->toBe(strlen('بافو'))
        ->and(ZatcaQr::decode($payload))->toBe($fields);
});

it('matches the published phase 1 reference vector byte for byte', function () {
    $payload = ZatcaQr::encode([
        1 => 'Bobs Records',
        2 => '310122393500003',
        3 => ZatcaQr::timestamp(new DateTimeImmutable('2022-04-25 18:30:00', new DateTimeZone('Asia/Riyadh'))),
        4 => ZatcaQr::amount(100_000),
        5 => ZatcaQr::amount(15_000),
    ]);

    expect($payload)->toBe('AQxCb2JzIFJlY29yZHMCDzMxMDEyMjM5MzUwMDAwMwMUMjAyMi0wNC0yNVQxNTozMDowMFoEBzEwMDAuMDAFBjE1MC4wMA==')
        ->and(bin2hex((string) base64_decode($payload, true)))->toBe(
            '010c'.bin2hex('Bobs Records')
            .'020f'.bin2hex('310122393500003')
            .'0314'.bin2hex('2022-04-25T15:30:00Z')
            .'0407'.bin2hex('1000.00')
            .'0506'.bin2hex('150.00'),
        );
});

it('counts lengths in UTF-8 bytes, not characters', function () {
    $name = 'بافو للتقنية'; // 12 characters, 23 bytes

    $binary = (string) base64_decode(ZatcaQr::encode([1 => $name, 2 => '399999999900003']), true);

    expect(mb_strlen($name))->toBe(12)
        ->and(ord($binary[1]))->toBe(23)
        ->and(substr($binary, 2, 23))->toBe($name)
        ->and(ord($binary[25]))->toBe(2)
        ->and(ord($binary[26]))->toBe(15)
        ->and(ZatcaQr::encode([1 => $name, 2 => '399999999900003']))->toBe('ARfYqNin2YHZiCDZhNmE2KrZgtmG2YrYqQIPMzk5OTk5OTk5OTAwMDAz');
});

it('refuses a value longer than 255 bytes', function () {
    ZatcaQr::encode([1 => str_repeat('ب', 128)]); // 256 bytes
})->throws(InvalidArgumentException::class);

it('writes the timestamp in UTC with a Z', function () {
    expect(ZatcaQr::timestamp(new DateTimeImmutable('2026-01-01 00:15:30.250', new DateTimeZone('Asia/Riyadh'))))
        ->toBe('2025-12-31T21:15:30Z');
});

it('formats halalas as decimal strings', function (int $minor, string $expected) {
    expect(ZatcaQr::amount($minor))->toBe($expected);
})->with([
    [172_500, '1725.00'],
    [22_505, '225.05'],
    [7, '0.07'],
    [0, '0.00'],
    [-15_000, '-150.00'],
]);

it('checks the seller before a tax invoice is issued', function (array $seller, bool $production, array $problems) {
    $complete = ['name_ar' => 'شركة بافو', 'vat_number' => '310122393500003', 'cr_number' => '1010101010', 'address' => 'الرياض'];

    expect(SellerProfile::problems(array_filter([...$complete, ...$seller], static fn (?string $value): bool => $value !== null), $production))->toBe($problems);
})->with([
    'complete' => [[], true, []],
    'complete without a CR number' => [['cr_number' => null], true, []],
    'English name only' => [['name_ar' => '', 'name_en' => 'BAFO Co.'], true, []],
    'VAT number missing' => [['vat_number' => ''], true, [SellerProfile::VAT_MISSING]],
    'VAT number absent' => [['vat_number' => null], false, [SellerProfile::VAT_MISSING]],
    'VAT number blank' => [['vat_number' => '   '], false, [SellerProfile::VAT_MISSING]],
    'placeholder VAT in production' => [['vat_number' => '300000000000003'], true, [SellerProfile::VAT_MISSING]],
    'placeholder VAT elsewhere' => [['vat_number' => '300000000000003'], false, []],
    'VAT number too short' => [['vat_number' => '31012239350000'], false, [SellerProfile::VAT_INVALID]],
    'VAT number not ending in 3' => [['vat_number' => '310122393500001'], false, [SellerProfile::VAT_INVALID]],
    'placeholder name in production' => [['name_ar' => 'BAFO (placeholder)'], true, [SellerProfile::NAME_MISSING]],
    'no name' => [['name_ar' => null], false, [SellerProfile::NAME_MISSING]],
    'name too long for the QR' => [['name_ar' => str_repeat('ب', 128)], false, [SellerProfile::NAME_TOO_LONG]],
    'no address' => [['address' => ''], false, [SellerProfile::ADDRESS_MISSING]],
    'placeholder address in production' => [['address' => 'Riyadh, Saudi Arabia (placeholder)'], true, [SellerProfile::ADDRESS_MISSING]],
    'placeholder CR number in production' => [['cr_number' => '0000000000'], true, [SellerProfile::CR_PLACEHOLDER]],
    'all the shipped placeholders elsewhere' => [['name_ar' => 'BAFO (placeholder)', 'vat_number' => '300000000000003', 'cr_number' => '0000000000', 'address' => 'Riyadh, Saudi Arabia (placeholder)'], false, []],
    'all the shipped placeholders in production' => [['name_ar' => 'BAFO (placeholder)', 'vat_number' => '300000000000003', 'cr_number' => '0000000000', 'address' => 'Riyadh, Saudi Arabia (placeholder)'], true, [
        SellerProfile::NAME_MISSING, SellerProfile::VAT_MISSING, SellerProfile::ADDRESS_MISSING, SellerProfile::CR_PLACEHOLDER,
    ]],
]);

it('reports every problem of an empty seller', function () {
    expect(SellerProfile::problems([], true))->toBe([SellerProfile::NAME_MISSING, SellerProfile::VAT_MISSING, SellerProfile::ADDRESS_MISSING]);
});
